<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','ProductionPolicy','ProductionFixture','ConsumptionPolicy','ConsumptionFixture','RetentionPolicy','RetentionFixture','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','PurchaseFixture','SalePolicy','SaleFixture'] as $name) { require __DIR__.'/../app/Domain/Store/'.$name.'.php'; }
use App\Domain\Store\SalePolicy as S;
use App\Domain\Store\PurchasePolicy as P;
use App\Domain\Store\ResourceCatalog as C;
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Sale check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
$hash=S::catalogHash(); $initialStock=F::STOCK;
foreach (C::entries(C::JULY) as $asset=>$item) {
    $stock=$initialStock;$stock[$asset]=S::MAX_QUANTITY;$price=$item['sell'];$store=$item['store'];
    if ($price===null) { check(rejects(fn()=>S::settle(0,$stock,35,100,100,$hash,$store,$asset,1))); continue; }
    for ($q=1;$q<=100;$q++) {
        $stock[$asset]=$q;
        $r=S::settle(0,$stock,35,100,100,$hash,$store,$asset,$q);
        check($r['cash_after']===$price*$q && $r['proceeds_cents']===$price*$q && $r['stock_after']===0 && $r['turn_cost']===0);
        check(rejects(fn()=>S::settle(0,$stock,35,100,100,$hash,$store,$asset,$q+1)));
        check(rejects(fn()=>S::settle(PHP_INT_MAX-$price*$q+1,$stock,35,100,100,$hash,$store,$asset,$q)));
        $r=S::settle(PHP_INT_MAX-$price*$q,$stock,35,100,100,$hash,$store,$asset,$q);check($r['cash_after']===PHP_INT_MAX);
    }
    $stock[$asset]=S::MAX_QUANTITY;
    check(S::settle(0,$stock,35,100,100,$hash,$store,$asset,S::MAX_QUANTITY)['cash_after']===$price*S::MAX_QUANTITY);
    foreach ([0,-1,1.5,'1',null,true,S::MAX_QUANTITY+1,PHP_INT_MAX] as $bad) { check(rejects(fn()=>S::settle(0,$stock,35,100,100,$hash,$store,$asset,$bad))); }
}
$stock=$initialStock;$stock['RES-011']=2;
check(S::settle(0,$stock,35,100,100,$hash,'STORE-002','RES-011',2)['cash_after']===79600);
check(rejects(fn()=>S::settle(0,$stock,35,100,100,str_repeat('0',64),'STORE-002','RES-011',1)));
check(rejects(fn()=>S::settle(0,$stock,35,100,100,$hash,'STORE-001','RES-011',1)));
foreach (['RES-001','RES-002','RES-003','RES-014','RES-999'] as $asset) { check(rejects(fn()=>S::settle(0,$stock,35,100,100,$hash,'STORE-001',$asset,1))); }
check(S::settle(0,$initialStock,35,100,100,$hash,'STORE-004','RES-006',1)['crew_morale_after']===0);
check(S::settle(0,$initialStock,35,100,100,$hash,'STORE-002','RES-010',1)['enforcer_morale_after']===99);
$m=\App\Domain\Store\SaleFixture::manifest();check(!$m->live_activation && $m->purchasing->sellingEnabled && $m->selling->historicalTurnCost===null && $m->selling->historicalQuantityLimits===null);
check(!\App\Domain\Store\PurchaseFixture::manifest()->purchasing->sellingEnabled);
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$initial=[];foreach (['RES-001'=>10000,'RES-002'=>0]+$initialStock as $asset=>$v) { $initial[$asset]=[0,$v,$v]; }
$p=P::settle(10000,$initialStock,35,100,100,$hash,'STORE-004','RES-006',3)+['request_id'=>'purchase-request-01','requested_revision'=>0,'result_revision'=>1,'occurred_epoch'=>1];
$stock=$initialStock;$stock['RES-006']=4;
$q=S::settle(7000,$stock,35,100,100,$hash,'STORE-004','RES-006',4)+['request_id'=>'selling-request-01','requested_revision'=>1,'result_revision'=>2,'occurred_epoch'=>2];$stock['RES-006']=0;
$events=[event(1,'initialize',0,0,0),event(2,'purchase',1,0,0),event(3,'sale',2,0,0),event(4,'ordinary_turns',600,0,600,1)];
$deltas=[1=>$initial,2=>['RES-001'=>[10000,7000,-3000],'RES-006'=>[1,4,3]],3=>['RES-001'=>[7000,8200,1200],'RES-006'=>[4,0,-4]],4=>['RES-002'=>[0,2,2]]];
$state=['revision'=>3,'cash_cents'=>8200,'turns'=>2,'turn_boundary'=>600,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>0,'enforcer_morale'=>100];
$a=[0,10000,$state,$stock,$events,$deltas,[],true,[],true,[],true,[],true,[],true,[],true,[2=>$p],true,[3=>$q],true];
L::verify(...$a);check(true);
foreach ($q as $key=>$value) { $b=$a;$b[20][3][$key]=is_int($value)?$value+1:'bad';check(rejects(fn()=>L::verify(...$b))); }
$b=$a;$b[21]=false;check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[20]=[];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[20][99]=$q;check(rejects(fn()=>L::verify(...$b)));
$b=$a;unset($b[5][3]['RES-006']);check(rejects(fn()=>L::verify(...$b)));
$b=$a;++$b[2]['cash_cents'];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[20][3]['request_id']=$p['request_id'];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[2]['crew_morale']=100;check(rejects(fn()=>L::verify(...$b)));
// A subsequent production action observes post-sale stock and morale.
$b=$a;$out=\App\Domain\Empire\ProductionPolicy::settle(2,0,1,100,2);$inc=\App\Domain\Empire\IncomePolicy::settle(8200,1,2,35);
$b[4][]=event(5,'produce',601,600,600);$b[5][5]=['RES-001'=>[8200,$inc['cash'],$inc['retained']],'RES-002'=>[2,0,-2],'RES-006'=>[0,$out['goods'],$out['produced']]];
$b[12][5]=['request_id'=>'produce-request-01','requested_revision'=>3,'result_revision'=>4,'occurred_epoch'=>601,'spent_turns'=>2,'pre_enforcers'=>1,'pre_morale'=>100,'rate_hundredths'=>100,'produced'=>$out['produced'],'pre_crew'=>1,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$inc['gross'],'crew_share_cents'=>$inc['crew_share'],'retained_cents'=>$inc['retained'],'cash_before'=>8200,'cash_after'=>$inc['cash']];
$b[3]['RES-006']=$out['goods'];$c=\App\Domain\Empire\ConsumptionPolicy::settle($b[3],array_fill_keys(['RES-005','RES-006','RES-007'],0),1,1,2,35,0,100);
$b[4][]=event(6,'consume',601,600,600);$b[14][6]=['action_event_id'=>5,'result_revision'=>5,'payload'=>$c];
foreach ($c['flows'] as $asset=>$f) { $b[5][6][$asset]=[$f['stock_before'],$f['stock_after'],-$f['used']];$b[3][$asset]=$f['stock_after']; }
$b[2]['revision']=5;$b[2]['cash_cents']=$inc['cash'];$b[2]['turns']=0;$b[2]['crew_morale']=$c['crew_after'];$b[2]['enforcer_morale']=$c['enforcer_after'];L::verify(...$b);check(true);
$bad=$b;$bad[12][5]['request_id']=$q['request_id'];check(rejects(fn()=>L::verify(...$bad)));
$bad=$b;$bad[14][6]['payload']['flows']['RES-006']['stock_before']=4;check(rejects(fn()=>L::verify(...$bad)));
echo "PASS: $n sale and ledger assertions\n";
