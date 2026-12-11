<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','ProductionPolicy','ProductionFixture','ConsumptionPolicy','ConsumptionFixture','RetentionPolicy','RetentionFixture','LedgerAudit'] as $n) { require __DIR__.'/../app/Domain/Empire/'.$n.'.php'; }
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','PurchaseFixture','SalePolicy','SaleFixture'] as $n) { require __DIR__.'/../app/Domain/Store/'.$n.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
require __DIR__.'/../app/Domain/Rounds/RoundPolicy.php';
foreach (['EncounterPolicy','EncounterFixture','SkirmishFixture','SkirmishPolicy'] as $n) { require __DIR__.'/../app/Domain/Competition/'.$n.'.php'; }
use App\Domain\Competition\SkirmishPolicy as P;
use App\Domain\Competition\SkirmishFixture as F;
use App\Domain\Competition\EncounterFixture as E;
use App\Domain\Empire\EmpireFixture as I;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Skirmish check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
$hash=F::hash();$enc=['id'=>1,'target_empire_id'=>2,'category'=>'PVP-001','competition_hash'=>E::hash(),'record_status'=>'UNSETTLED','turn_cost_reference'=>2,'turns_charged'=>0,'actor_revision'=>4,'target_revision'=>5,'occurred_epoch'=>100];
for ($t=0;$t<=200;$t++) { for ($v=0;$v<=10;$v++) {
    if ($t<2 || $v===0) { check(rejects(fn()=>P::settle($t,$v,4,5,$enc,100,$hash)));continue; }
    $q=P::settle($t,$v,4,5,$enc,100,$hash);check($q['turn_before']===$t && $q['turn_after']===$t-2 && $q['outcome']==='TEST_NO_EFFECT' && $q===P::settle($t,$v,4,5,$enc,100,$hash));
} }
foreach ([-1,201,PHP_INT_MAX] as $t) { check(rejects(fn()=>P::settle($t,1,4,5,$enc,100,$hash))); }
foreach (['id'=>0,'target_empire_id'=>0,'category'=>'PVP-002','competition_hash'=>'bad','record_status'=>'STALE','turn_cost_reference'=>3,'turns_charged'=>2,'actor_revision'=>3,'target_revision'=>6,'occurred_epoch'=>101] as $key=>$bad) { $x=$enc;$x[$key]=$bad;check(rejects(fn()=>P::settle(5,1,4,5,$x,100,$hash))); }
check(rejects(fn()=>P::settle(5,1,4,5,$enc,100,str_repeat('0',64))));
$x=$enc;$x['actor_revision']=PHP_INT_MAX;check(rejects(fn()=>P::settle(5,1,PHP_INT_MAX,5,$x,100,$hash)));
$m=F::manifest();check(!$m->live_activation && !$m->roundEligible && !$m->historicalSettlementEnabled && $m->testSettlementEnabled && $m->losses===null && $m->rewards===null && $m->effectiveness===null);
// Build a valid funded history: two deterministic scouting actions, then purchase one vehicle.
$stock=I::STOCK;$cash=10000;$turns=0;$boundary=0;$cm=100;$em=100;$events=[];$deltas=[];$scouts=[];$incomes=[];$cons=[];$buys=[];$carry=array_fill_keys(\App\Domain\Empire\ConsumptionPolicy::RESOURCES,0);
function ev(array &$events,string $kind,int $now,int $before,int $after,int $intervals=0,int $discard=0): int { $id=count($events)+1;$events[]=['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$before,'boundary_after'=>$after,'intervals'=>$intervals,'discarded_turns'=>$discard];return $id; }
$id=ev($events,'initialize',0,0,0);foreach (['RES-001'=>$cash,'RES-002'=>0]+$stock as $asset=>$v) { $deltas[$id][$asset]=[0,$v,$v]; }
foreach ([60000,120000] as $now) {
    $a=\App\Domain\Empire\OrdinaryTurns::reconcile($turns,$boundary,$now);$id=ev($events,'ordinary_turns',$now,$boundary,$a['boundary'],$a['intervals'],$a['discarded']);$deltas[$id]=['RES-002'=>[$turns,$a['balance'],$a['granted']]];$turns=$a['balance'];$boundary=$a['boundary'];
    $pc=$stock['RES-003'];$pe=$stock['RES-004'];$inc=\App\Domain\Empire\IncomePolicy::settle($cash,$pc,$turns,35);$seed=hash('sha256',(string)$now);$draw=\App\Domain\Empire\ScoutPolicy::recruit('ACT-001',$turns,$seed);$t=$turns;
    $id=ev($events,'scout',$now,$boundary,$boundary);$scouts[$id]=['request_id'=>'skirmish-scout-0'.$id,'district'=>'ACT-001','seed'=>$seed,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now,'spent_turns'=>$t,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']];
    $incomes[$id]=['pre_crew'=>$pc,'spent_turns'=>$t,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$inc['gross'],'crew_share_cents'=>$inc['crew_share'],'retained_cents'=>$inc['retained'],'cash_before'=>$cash,'cash_after'=>$inc['cash']];
    $deltas[$id]=['RES-001'=>[$cash,$inc['cash'],$inc['retained']],'RES-002'=>[$turns,0,-$turns]];$cash=$inc['cash'];$turns=0;
    foreach (['RES-003'=>$draw['crew'],'RES-004'=>$draw['enforcers']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$stock[$asset]+$v,$v];$stock[$asset]+=$v; }
    $c=\App\Domain\Empire\ConsumptionPolicy::settle($stock,$carry,$pc,$pe,$t,35,$cm,$em);$action=$id;$id=ev($events,'consume',$now,$boundary,$boundary);$cons[$id]=['action_event_id'=>$action,'result_revision'=>$id-1,'payload'=>$c];
    foreach ($c['flows'] as $asset=>$f) { $deltas[$id][$asset]=[$f['stock_before'],$f['stock_after'],-$f['used']];$stock[$asset]=$f['stock_after'];$carry[$asset]=$f['carry_after']; }
    $cm=$c['crew_after'];$em=$c['enforcer_after'];
}
$id=ev($events,'purchase',120001,$boundary,$boundary);$q=\App\Domain\Store\PurchasePolicy::settle($cash,$stock,35,$cm,$em,\App\Domain\Store\PurchasePolicy::catalogHash(),'STORE-003','RES-009',1)+['request_id'=>'skirmish-buy-0001','requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>120001];$buys[$id]=$q;$deltas[$id]=['RES-001'=>[$cash,$q['cash_after'],-$q['cost_cents']],'RES-009'=>[0,1,1]];$cash=$q['cash_after'];$stock['RES-009']=1;$cm=$q['crew_morale_after'];$em=$q['enforcer_morale_after'];
$id=ev($events,'ordinary_turns',120600,$boundary,120600,1);$deltas[$id]=['RES-002'=>[0,2,2]];$boundary=120600;
$enc['actor_revision']=$id-1;$enc['occurred_epoch']=120600;$id=ev($events,'skirmish_test',120601,$boundary,$boundary);$q=P::settle(2,1,$id-2,5,$enc,120601,$hash)+['encounter'=>$enc];$deltas[$id]=['RES-002'=>[2,0,-2]];
$state=['revision'=>$id-1,'cash_cents'=>$cash,'turns'=>0,'turn_boundary'=>$boundary,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
$args=[0,200000,$state,$stock,$events,$deltas,[],true,$scouts,true,$incomes,true,[],true,$cons,true,[],true,$buys,true,[],true,[$id=>$q]];L::verify(...$args);check(true);
foreach ($q as $key=>$value) { if ($key==='encounter') { continue; } $bad=$args;$bad[22][$id][$key]=is_int($value)?$value+1:'bad';check(rejects(fn()=>L::verify(...$bad))); }
$bad=$args;$bad[22]=[];check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;$bad[22][99]=$q;check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;$bad[21]=false;check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;$bad[5][$id]['RES-001']=[$cash,$cash+1,1];check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;++$bad[2]['turns'];check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;$bad[22][$id]['encounter']['occurred_epoch']=120599;check(rejects(fn()=>L::verify(...$bad)));
// Reaccrue turns, attempt another settlement of the same encounter identity.
$bad=$args;$i=ev($bad[4],'ordinary_turns',121200,$boundary,121200,1);$bad[5][$i]=['RES-002'=>[0,2,2]];$enc['actor_revision']=$i-1;$enc['occurred_epoch']=121200;$i=ev($bad[4],'skirmish_test',121201,121200,121200);$bad[22][$i]=P::settle(2,1,$i-2,5,$enc,121201,$hash)+['encounter'=>$enc];$bad[5][$i]=['RES-002'=>[2,0,-2]];check(rejects(fn()=>L::verify(...$bad)));
echo "PASS: $n skirmish assertions; manifest $hash\n";
