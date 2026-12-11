<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','ProductionPolicy','ProductionFixture','ConsumptionPolicy','ConsumptionFixture','RetentionPolicy','RetentionFixture','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','PurchaseFixture'] as $name) { require __DIR__.'/../app/Domain/Store/'.$name.'.php'; }
use App\Domain\Store\PurchasePolicy as P;
use App\Domain\Store\PurchaseFixture;
use App\Domain\Store\ResourceCatalog as C;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Empire\ConsumptionPolicy as U;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Purchase check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
$hash=P::catalogHash(); $stock=F::STOCK;
foreach (C::entries(C::JULY) as $asset=>$item) {
    $price=$item['buy']; $store=$item['store'];
    for ($q=1;$q<=100;$q++) {
        $r=P::settle($price*$q,$stock,35,100,100,$hash,$store,$asset,$q);
        check($r['cash_after']===0 && $r['cost_cents']===$price*$q && $r['stock_after']===$stock[$asset]+$q && $r['turn_cost']===0);
        check(rejects(fn()=>P::settle($price*$q-1,$stock,35,100,100,$hash,$store,$asset,$q)));
    }
    $r=P::settle(PHP_INT_MAX,$stock,35,100,100,$hash,$store,$asset,P::MAX_QUANTITY);
    check($r['cash_after']===PHP_INT_MAX-$price*P::MAX_QUANTITY);
    foreach ([0,-1,1.5,'1',null,true,P::MAX_QUANTITY+1,PHP_INT_MAX] as $bad) { check(rejects(fn()=>P::settle(PHP_INT_MAX,$stock,35,100,100,$hash,$store,$asset,$bad))); }
    $overflow=$stock;$overflow[$asset]=PHP_INT_MAX;
    check(rejects(fn()=>P::settle(PHP_INT_MAX,$overflow,35,100,100,$hash,$store,$asset,1)));
}
check(rejects(fn()=>P::settle(10000,$stock,35,100,100,str_repeat('0',64),'STORE-001','RES-005',1)));
check(rejects(fn()=>P::settle(10000,$stock,35,100,100,$hash,'STORE-002','RES-005',1)));
foreach (['RES-001','RES-002','RES-003','RES-014','RES-999'] as $asset) { check(rejects(fn()=>P::settle(10000,$stock,35,100,100,$hash,'STORE-001',$asset,1))); }
$low=$stock;$low['RES-005']=0;$low['RES-006']=0;$low['RES-007']=0;
$r=P::settle(10000,$low,35,0,99,$hash,'STORE-001','RES-005',10);check($r['crew_morale_after']===0);
$low['RES-005']=10;$r=P::settle(10000,$low,35,0,99,$hash,'STORE-004','RES-006',1);check($r['crew_morale_after']===100);
$r=P::settle(10000,$low,35,0,99,$hash,'STORE-001','RES-007',1);check($r['enforcer_morale_after']===100);
$m=PurchaseFixture::manifest();check($m->live_activation===false && $m->purchasing->sellingEnabled===false && $m->purchasing->historicalTurnCost===null && $m->purchasing->historicalQuantityLimits===null);
check(!property_exists(\App\Domain\Empire\RetentionFixture::manifest(),'purchasing'));
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$initial=[];foreach (['RES-001'=>10000,'RES-002'=>0]+$stock as $asset=>$v) { $initial[$asset]=[0,$v,$v]; }
$q=P::settle(10000,$stock,35,100,100,$hash,'STORE-001','RES-005',10)+['request_id'=>'purchase-request-01','requested_revision'=>0,'result_revision'=>1,'occurred_epoch'=>1];
$stock['RES-005']=20;
$events=[event(1,'initialize',0,0,0),event(2,'purchase',1,0,0),event(3,'ordinary_turns',600,0,600,1)];
$deltas=[1=>$initial,2=>['RES-001'=>[10000,9000,-1000],'RES-005'=>[10,20,10]],3=>['RES-002'=>[0,2,2]]];
$state=['revision'=>2,'cash_cents'=>9000,'turns'=>2,'turn_boundary'=>600,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$a=[0,10000,$state,$stock,$events,$deltas,[],true,[],true,[],true,[],true,[],true,[],true,[2=>$q],true];
L::verify(...$a);check(true);
foreach ($q as $key=>$value) { $b=$a;$b[18][2][$key]=is_int($value)?$value+1:'bad';check(rejects(fn()=>L::verify(...$b))); }
$b=$a;$b[19]=false;check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[18]=[];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[18][99]=$q;check(rejects(fn()=>L::verify(...$b)));
$b=$a;unset($b[5][2]['RES-005']);check(rejects(fn()=>L::verify(...$b)));
$b=$a;++$b[2]['cash_cents'];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[4][]=event(4,'purchase',601,600,600);$b[18][4]=P::settle(9000,$stock,35,100,100,$hash,'STORE-001','RES-005',1)+['request_id'=>$q['request_id'],'requested_revision'=>2,'result_revision'=>3,'occurred_epoch'=>601];check(rejects(fn()=>L::verify(...$b)));
// Purchase stock is visible to subsequent production and consumption replay.
$b=$a;$out=\App\Domain\Empire\ProductionPolicy::settle(2,1,1,100,2);$inc=\App\Domain\Empire\IncomePolicy::settle(9000,1,2,35);
$b[4][]=event(4,'produce',601,600,600);$b[5][4]=['RES-001'=>[9000,$inc['cash'],$inc['retained']],'RES-002'=>[2,0,-2],'RES-006'=>[1,$out['goods'],$out['produced']]];
$b[12][4]=['request_id'=>'produce-request-01','requested_revision'=>2,'result_revision'=>3,'occurred_epoch'=>601,'spent_turns'=>2,'pre_enforcers'=>1,'pre_morale'=>100,'rate_hundredths'=>100,'produced'=>$out['produced'],'pre_crew'=>1,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$inc['gross'],'crew_share_cents'=>$inc['crew_share'],'retained_cents'=>$inc['retained'],'cash_before'=>9000,'cash_after'=>$inc['cash']];
$b[3]['RES-006']=$out['goods'];$c=U::settle($b[3],array_fill_keys(U::RESOURCES,0),1,1,2,35,100,100);
$b[4][]=event(5,'consume',601,600,600);$b[14][5]=['action_event_id'=>4,'result_revision'=>4,'payload'=>$c];
foreach ($c['flows'] as $asset=>$f) { $b[5][5][$asset]=[$f['stock_before'],$f['stock_after'],-$f['used']];$b[3][$asset]=$f['stock_after']; }
$b[2]['revision']=4;$b[2]['cash_cents']=$inc['cash'];$b[2]['turns']=0;$b[2]['crew_morale']=$c['crew_after'];$b[2]['enforcer_morale']=$c['enforcer_after'];L::verify(...$b);check(true);
$bad=$b;$bad[12][4]['request_id']=$q['request_id'];check(rejects(fn()=>L::verify(...$bad)));
$bad=$b;$bad[14][5]['payload']['flows']['RES-005']['stock_before']=10;check(rejects(fn()=>L::verify(...$bad)));
echo "PASS: $n purchase and ledger assertions\n";
