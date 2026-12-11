<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ConsumptionPolicy','LedgerAudit','PartialValuation'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','SalePolicy'] as $name) { require __DIR__.'/../app/Domain/Store/'.$name.'.php'; }
use App\Domain\Empire\PartialValuation as V;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Store\ResourceCatalog as C;
use App\Domain\Store\PurchasePolicy as B;
use App\Domain\Store\SalePolicy as S;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Valuation check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
$units=['RES-003'=>200000,'RES-004'=>75000,'RES-005'=>10,'RES-006'=>300,'RES-008'=>500,'RES-009'=>300000];
check(V::UNIT_CENTS===$units);
$zero=array_fill_keys(array_keys(F::STOCK),0);$r=V::project(0,$zero);
check($r['partial_net_worth_cents']===0 && !$r['is_complete'] && !$r['ranking_allowed'] && $r['complete_net_worth_cents']===null && $r['historical_rounding']===null);
check($r['unvalued_resources']===['RES-007','RES-010','RES-011','RES-012','RES-013'] && $r['excluded_resources']===['RES-002','RES-014']);
foreach ($r['unvalued_resources'] as $id) { check($r['breakdown'][$id]===['quantity'=>0,'unit_cents'=>null,'value_cents'=>null,'status'=>'unknown']); }
$s=$zero;$s['RES-003']=10;$s['RES-004']=5;$s['RES-009']=2;$s['RES-008']=4;$s['RES-006']=100;$s['RES-005']=50;
check(V::project(100000,$s)['partial_net_worth_cents']===3107500);
foreach ($units as $id=>$unit) {
    for ($q=0;$q<=1000;$q++) { $s=$zero;$s[$id]=$q;$r=V::project(123,$s);check($r['partial_net_worth_cents']===123+$q*$unit && $r['breakdown'][$id]['value_cents']===$q*$unit); }
    $s=$zero;$s[$id]=intdiv(PHP_INT_MAX,$unit);check(V::project(PHP_INT_MAX%$unit,$s)['partial_net_worth_cents']===PHP_INT_MAX);
    check(rejects(fn()=>V::project(PHP_INT_MAX%$unit+1,$s)));++$s[$id];check(rejects(fn()=>V::project(0,$s)));
}
check(V::project(PHP_INT_MAX,$zero)['partial_net_worth_cents']===PHP_INT_MAX);
foreach ($r['unvalued_resources'] as $id) { $s=$zero;$s[$id]=PHP_INT_MAX;$v=V::project(1,$s);check($v['partial_net_worth_cents']===1 && $v['breakdown'][$id]['quantity']===PHP_INT_MAX && $v['breakdown'][$id]['value_cents']===null); }
check(rejects(fn()=>V::project(-1,$zero)));
foreach (array_keys($zero) as $id) { $s=$zero;unset($s[$id]);check(rejects(fn()=>V::project(0,$s)));foreach ([-1,1.5,'1',true,null] as $bad) { $s=$zero;$s[$id]=$bad;check(rejects(fn()=>V::project(0,$s))); } }
foreach (['RES-001','RES-002','RES-014','RES-999'] as $id) { $s=$zero;$s[$id]=1;check(rejects(fn()=>V::project(0,$s))); }
$hash=B::catalogHash();
foreach (C::entries(C::JULY) as $id=>$item) {
    foreach (['buy','sell'] as $direction) {
        if ($item[$direction]===null) { continue; }
        for ($q=1;$q<=100;$q++) {
            $s=F::STOCK;$s[$id]=100;$cash=1000000000;$before=V::project($cash,$s);
            $out=$direction==='buy'?B::settle($cash,$s,35,100,100,$hash,$item['store'],$id,$q):S::settle($cash,$s,35,100,100,$hash,$item['store'],$id,$q);
            $s[$id]=$out['stock_after'];$after=V::project($out['cash_after'],$s);
            $delta=($direction==='buy'?-1:1)*$q*$item[$direction]+($direction==='buy'?1:-1)*$q*($units[$id]??0);
            check($after['partial_net_worth_cents']-$before['partial_net_worth_cents']===$delta && $after['breakdown'][$id]['value_cents']===(isset($units[$id])?$units[$id]*$s[$id]:null));
        }
    }
}
// A real replayable mixed purchase/sale history, starting with the standard fixture.
$stock=F::STOCK;$cash=10000;$cm=100;$em=100;$events=[];$deltas=[];$buys=[];$sales=[];
function ev(array &$events,string $kind,int $now): int { $id=count($events)+1;$events[]=['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>0,'boundary_after'=>0,'intervals'=>0,'discarded_turns'=>0];return $id; }
$id=ev($events,'initialize',0);foreach (['RES-001'=>$cash,'RES-002'=>0]+$stock as $asset=>$v) { $deltas[$id][$asset]=[0,$v,$v]; }
foreach ([['purchase','STORE-004','RES-006',3],['sale','STORE-004','RES-006',4],['purchase','STORE-001','RES-005',2],['purchase','STORE-001','RES-007',1],['sale','STORE-002','RES-010',1]] as [$kind,$store,$asset,$qty]) {
    $before=V::project($cash,$stock);$id=ev($events,$kind,count($events));
    $q=($kind==='purchase'?B::settle($cash,$stock,35,$cm,$em,$hash,$store,$asset,$qty):S::settle($cash,$stock,35,$cm,$em,$hash,$store,$asset,$qty))+['request_id'=>'valuation-store-'.$id,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$id-1];
    if ($kind==='purchase') { $buys[$id]=$q; } else { $sales[$id]=$q; }
    $deltas[$id]=['RES-001'=>[$cash,$q['cash_after'],$q['cash_after']-$cash],$asset=>[$stock[$asset],$q['stock_after'],$q['stock_after']-$stock[$asset]]];
    $cash=$q['cash_after'];$stock[$asset]=$q['stock_after'];$cm=$q['crew_morale_after'];$em=$q['enforcer_morale_after'];
    $state=['revision'=>$id-1,'cash_cents'=>$cash,'turns'=>0,'turn_boundary'=>0,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
    $args=[0,1000,$state,$stock,$events,$deltas,[],true,[],true,[],true,[],true,[],true,[],true,$buys,true,$sales,true];L::verify(...$args);check(true);
    $after=V::project($cash,$stock);check($after['partial_net_worth_cents']-$before['partial_net_worth_cents']===$deltas[$id]['RES-001'][2]+$deltas[$id][$asset][2]*($units[$asset]??0));
}
$bad=$args;++$bad[3]['RES-010'];check(rejects(fn()=>L::verify(...$bad)));
$bad=$args;++$bad[20][$id]['proceeds_cents'];check(rejects(fn()=>L::verify(...$bad)));
if (!in_array('--pure-only',$argv,true)) {
    $raw=file_get_contents(__DIR__.'/../docs/pw5-reconstruction/v0.0K.6-ruleset-rc1.json');
    check(sha1('blob '.strlen($raw)."\0".$raw)===V::RC1_BLOB);
    $rc=json_decode($raw,true,512,JSON_THROW_ON_ERROR);check($rc['historicalReference']['values']['partialValuationUnitCents']===V::UNIT_CENTS && $rc['historicalReference']['values']['cashAtFaceValue']===true);
}
echo "PASS: $n partial valuation assertions\n";
