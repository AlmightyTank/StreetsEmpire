<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','IncomePolicy','ConsumptionPolicy','LedgerAudit','EquipmentInventory'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','SalePolicy'] as $name) { require __DIR__.'/../app/Domain/Store/'.$name.'.php'; }
use App\Domain\Empire\EquipmentInventory as E;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Empire\ScoutPolicy as S;
use App\Domain\Empire\IncomePolicy as I;
use App\Domain\Empire\ConsumptionPolicy as C;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Store\PurchasePolicy as B;
use App\Domain\Store\SalePolicy as V;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Equipment check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
for ($e=0;$e<=100;$e++) { for ($q=0;$q<=100;$q++) {
    $s=F::STOCK;$s['RES-004']=$e;$s['RES-010']=$q;$s['RES-011']=2;$s['RES-012']=3;$s['RES-013']=4;$s['RES-009']=$q;
    $r=E::project($s);$total=$q+9;
    check($r['total_equipment']===$total && $r['equipment_covered_count']===min($total,$e) && $r['equipment_shortage']===max(0,$e-$total) && $r['equipment_coverage_percent']===($e===0?100:min(100,intdiv($total*100,$e))) && $r['equipment_morale_penalty']===min(100,max(0,$e-$total)));
    check($r['theoretical_capacity']===$q*6 && $r['capacity_covered_count']===min($q*6,$e) && $r['capacity_shortage']===max(0,$e-$q*6));
} }
$s=F::STOCK;$s['RES-009']=intdiv(PHP_INT_MAX,6);$s['RES-004']=PHP_INT_MAX;$s['RES-010']=PHP_INT_MAX;
$r=E::project($s);check($r['theoretical_capacity']===$s['RES-009']*6 && !$r['capacity_overflow'] && $r['capacity_shortage']===PHP_INT_MAX%6 && $r['total_equipment']===PHP_INT_MAX);
++$s['RES-009'];$r=E::project($s);check($r['theoretical_capacity']===null && $r['capacity_overflow'] && $r['capacity_covered_count']===PHP_INT_MAX && $r['capacity_shortage']===0);
$s['RES-011']=1;check(rejects(fn()=>E::project($s)));
foreach (array_keys(F::STOCK) as $id) {
    $s=F::STOCK;unset($s[$id]);check(rejects(fn()=>E::project($s)));
    foreach ([-1,'1',1.0,true,null] as $v) { $s=F::STOCK;$s[$id]=$v;check(rejects(fn()=>E::project($s))); }
}
$s=F::STOCK;$s['RES-014']=1;check(rejects(fn()=>E::project($s)));
$r=E::project(F::STOCK);check($r['allocation_policy']===null && $r['combat_effectiveness']===null && $r['loss_policy']===null && $r['vehicle_combat_policy']===null);
function ev(array &$events,string $kind,int $now,int $from,int $to,int $intervals=0,int $discard=0): int { $id=count($events)+1;$events[]=['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>$discard];return $id; }
$stock=F::STOCK;$cash=10000;$turns=0;$boundary=0;$cm=100;$em=100;$events=[];$deltas=[];$scouts=[];$incomes=[];$cons=[];$buys=[];$sales=[];$carry=array_fill_keys(C::RESOURCES,0);
$id=ev($events,'initialize',0,0,0);foreach (['RES-001'=>$cash,'RES-002'=>0]+$stock as $asset=>$v) { $deltas[$id][$asset]=[0,$v,$v]; }
// Earn funds through actual deterministic scouting; no artificial cash injection.
foreach ([60000,120000] as $now) {
    $a=T::reconcile($turns,$boundary,$now);$id=ev($events,'ordinary_turns',$now,$boundary,$a['boundary'],$a['intervals'],$a['discarded']);$deltas[$id]=['RES-002'=>[$turns,$a['balance'],$a['granted']]];$turns=$a['balance'];$boundary=$a['boundary'];
    $pc=$stock['RES-003'];$pe=$stock['RES-004'];$inc=I::settle($cash,$pc,$turns,35);$seed=hash('sha256',(string)$now);$draw=S::recruit('ACT-001',$turns,$seed);$t=$turns;
    $id=ev($events,'scout',$now,$boundary,$boundary);$scouts[$id]=['request_id'=>'equipment-scout-'.$id,'district'=>'ACT-001','seed'=>$seed,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now,'spent_turns'=>$t,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']];
    $incomes[$id]=['pre_crew'=>$pc,'spent_turns'=>$t,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$inc['gross'],'crew_share_cents'=>$inc['crew_share'],'retained_cents'=>$inc['retained'],'cash_before'=>$cash,'cash_after'=>$inc['cash']];
    $deltas[$id]=['RES-001'=>[$cash,$inc['cash'],$inc['retained']],'RES-002'=>[$turns,0,-$turns]];$cash=$inc['cash'];$turns=0;
    foreach (['RES-003'=>$draw['crew'],'RES-004'=>$draw['enforcers']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$stock[$asset]+$v,$v];$stock[$asset]+=$v; }
    $c=C::settle($stock,$carry,$pc,$pe,$t,35,$cm,$em);$action=$id;$id=ev($events,'consume',$now,$boundary,$boundary);$cons[$id]=['action_event_id'=>$action,'result_revision'=>$id-1,'payload'=>$c];
    foreach ($c['flows'] as $asset=>$f) { $deltas[$id][$asset]=[$f['stock_before'],$f['stock_after'],-$f['used']];$stock[$asset]=$f['stock_after'];$carry[$asset]=$f['carry_after']; }
    $cm=$c['crew_after'];$em=$c['enforcer_after'];
}
$hash=B::catalogHash();$before=E::project($stock);$cashBefore=$cash;
foreach (['purchase','sale'] as $kind) { foreach (['RES-010','RES-011','RES-012','RES-013','RES-009'] as $asset) {
    $store=$asset==='RES-009'?'STORE-003':'STORE-002';$id=ev($events,$kind,120001,$boundary,$boundary);
    $q=($kind==='purchase'?B::settle($cash,$stock,35,$cm,$em,$hash,$store,$asset,1):V::settle($cash,$stock,35,$cm,$em,$hash,$store,$asset,1))+['request_id'=>'equipment-store-'.$id,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>120001];
    if ($kind==='purchase') { $buys[$id]=$q; } else { $sales[$id]=$q; }
    $deltas[$id]=['RES-001'=>[$cash,$q['cash_after'],$q['cash_after']-$cash],$asset=>[$stock[$asset],$q['stock_after'],$q['stock_after']-$stock[$asset]]];$cash=$q['cash_after'];$stock[$asset]=$q['stock_after'];$cm=$q['crew_morale_after'];$em=$q['enforcer_morale_after'];
    $state=['revision'=>$id-1,'cash_cents'=>$cash,'turns'=>$turns,'turn_boundary'=>$boundary,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
    $args=[0,200000,$state,$stock,$events,$deltas,[],true,$scouts,true,$incomes,true,[],true,$cons,true,[],true,$buys,true,$sales,true];L::verify(...$args);check(true);
    $projection=E::project($stock);check($projection['tiers']['RES-010']===$stock['RES-010'] && $projection['total_equipment']===array_sum($projection['tiers']) && $projection['theoretical_capacity']===$stock['RES-009']*6);
} }
check(E::project($stock)===$before);check($cash===$cashBefore-(25000+125000+250000+550000+500000)+(18800+39800+187500+412500+300000));
foreach ($sales as $id=>$q) { $bad=$args;++$bad[20][$id]['unit_cents'];check(rejects(fn()=>L::verify(...$bad)));$bad=$args;unset($bad[5][$id][$q['resource_id']]);check(rejects(fn()=>L::verify(...$bad))); }
$bad=$args;$bad[3]['RES-014']=1;check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;++$bad[3]['RES-009'];check(rejects(fn()=>L::verify(...$bad)));
echo "PASS: $n equipment and vehicle assertions\n";
