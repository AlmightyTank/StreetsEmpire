<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','IncomePolicy','ProductionPolicy','ConsumptionPolicy','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\ConsumptionPolicy as C;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Empire\ScoutPolicy as S;
use App\Domain\Empire\IncomePolicy as I;
use App\Domain\Empire\ProductionPolicy as P;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Consumption ledger check failed at '.$n); } ++$n; }
function rejects(array $a): bool { try { L::verify(...$a); return false; } catch (DomainException $e) { return true; } }
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$stock=F::STOCK;$initial=[];foreach (['RES-001'=>10000,'RES-002'=>0]+$stock as $k=>$v) { $initial[$k]=[0,$v,$v]; }
$events=[event(1,'initialize',0,0,0),event(2,'ordinary_turns',6000,0,6000,10)];
$deltas=[1=>$initial,2=>['RES-002'=>[0,20,20]]];$scouts=[];$incomes=[];$productions=[];$consumptions=[];$carry=array_fill_keys(C::RESOURCES,0);$cash=10000;$turns=20;$cm=100;$em=100;
foreach ([3=>'scout',5=>'produce',7=>'produce'] as $id=>$kind) {
    $t=5;$now=6000+$id;$pc=$stock['RES-003'];$pe=$stock['RES-004'];$income=I::settle($cash,$pc,$t,35);
    $receipt=['request_id'=>'action-request-000'.$id,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now,'spent_turns'=>$t];
    $money=['pre_crew'=>$pc,'spent_turns'=>$t,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$income['gross'],'crew_share_cents'=>$income['crew_share'],'retained_cents'=>$income['retained'],'cash_before'=>$cash,'cash_after'=>$income['cash']];
    $events[]=event($id,$kind,$now,6000,6000);
    $deltas[$id]=['RES-001'=>[$cash,$income['cash'],$income['retained']],'RES-002'=>[$turns,$turns-$t,-$t]];
    if ($kind==='scout') {
        $seed=str_repeat('a',64);$draw=S::recruit('ACT-001',$t,$seed);
        $scouts[$id]=$receipt+['district'=>'ACT-001','seed'=>$seed,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']];$incomes[$id]=$money;
        foreach (['RES-003'=>$draw['crew'],'RES-004'=>$draw['enforcers']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$stock[$asset]+$v,$v];$stock[$asset]+=$v; }
    } else {
        $out=P::settle($turns,$stock['RES-006'],$pe,$em,$t);
        $productions[$id]=$receipt+$money+['pre_enforcers'=>$pe,'pre_morale'=>$em,'rate_hundredths'=>100,'produced'=>$out['produced']];
        $deltas[$id]['RES-006']=[$stock['RES-006'],$out['goods'],$out['produced']];$stock['RES-006']=$out['goods'];
    }
    $cash=$income['cash'];$turns-=$t;
    $c=C::settle($stock,$carry,$pc,$pe,$t,35,$cm,$em);$events[]=event($id+1,'consume',$now,6000,6000);
    $consumptions[$id+1]=['action_event_id'=>$id,'result_revision'=>$id,'payload'=>$c];
    foreach ($c['flows'] as $asset=>$f) { $deltas[$id+1][$asset]=[$stock[$asset],$f['stock_after'],-$f['used']];$stock[$asset]=$f['stock_after'];$carry[$asset]=$f['carry_after']; }
    $cm=$c['crew_after'];$em=$c['enforcer_after'];
}
$state=['revision'=>7,'cash_cents'=>$cash,'turns'=>$turns,'turn_boundary'=>6000,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
$a=[0,10000,$state,$stock,$events,$deltas,[],true,$scouts,true,$incomes,true,$productions,true,$consumptions,true];
L::verify(...$a);check(true);
check($consumptions[4]['payload']['flows']['RES-005']['carry_after']===50);
check($productions[5]['pre_morale']===$consumptions[4]['payload']['enforcer_after']);
foreach (['demand','used','shortage','carry_before','carry_after','stock_before','stock_after'] as $field) { $b=$a;++$b[14][6]['payload']['flows']['RES-005'][$field];check(rejects($b)); }
foreach (['crew_before','crew_after','enforcer_before','enforcer_after'] as $field) { $b=$a;++$b[14][6]['payload'][$field];check(rejects($b)); }
$b=$a;++$b[14][6]['payload']['scores']['compensation'];check(rejects($b));
$b=$a;$b[14][6]['action_event_id']=3;check(rejects($b));
$b=$a;unset($b[14][6]);check(rejects($b));
$b=$a;$b[14][99]=$consumptions[6];check(rejects($b));
$b=$a;unset($b[5][6]['RES-007']);check(rejects($b));
$b=$a;$b[15]=false;check(rejects($b));
$b=$a;++$b[2]['crew_morale'];check(rejects($b));
$b=$a;++$b[12][5]['pre_morale'];check(rejects($b));
$b=$a;array_pop($b[4]);unset($b[14][8],$b[5][8]);check(rejects($b));
$oldState=['revision'=>1,'cash_cents'=>10000,'turns'=>20,'turn_boundary'=>6000,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
L::verify(0,10000,$oldState,F::STOCK,array_slice($events,0,2),array_slice($deltas,0,2,true),[],false);check(true);
echo "PASS: $n mixed consumption ledger assertions\n";
