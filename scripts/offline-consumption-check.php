<?php
declare(strict_types=1);
foreach (['CheckedAmount','EmpireFixture','RewardPolicy','ConsumptionPolicy'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\ConsumptionPolicy as P;
use App\Domain\Empire\EmpireFixture as F;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Consumption check failed at '.$n); } ++$n; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (DomainException $e) { return true; } }
for ($pop=0;$pop<=100;$pop++) {
    for ($carry=0;$carry<100;$carry++) {
        $turns=1+($pop*3+$carry)%200; $stock=($pop+$carry)%101;
        $total=$pop*$turns*10+$carry; $d=intdiv($total,100); $used=min($stock,$d);
        $r=P::flow($stock,$pop,$turns,$carry);
        check($r===['stock_before'=>$stock,'stock_after'=>$stock-$used,'demand'=>$d,'used'=>$used,'shortage'=>$d-$used,'carry_before'=>$carry,'carry_after'=>$total%100]);
        $a=P::flow($stock,$pop,1,$carry);
        if ($turns>1) {
            $b=P::flow($a['stock_after'],$pop,$turns-1,$a['carry_after']);
            check($a['demand']+$b['demand']===$r['demand'] && $a['used']+$b['used']===$r['used'] && $a['shortage']+$b['shortage']===$r['shortage'] && $b['carry_after']===$r['carry_after'] && $b['stock_after']===$r['stock_after']);
        }
    }
}
for ($pop=0;$pop<=100;$pop++) { for ($stock=0;$stock<=100;$stock++) { foreach ([10,100] as $factor) { check(P::coverage($stock,$pop,$factor)===($pop===0?100:min(100,intdiv($stock*$factor,$pop)))); } } }
check(P::coverage(PHP_INT_MAX,PHP_INT_MAX,10)===10);
check(P::coverage(PHP_INT_MAX-1,PHP_INT_MAX,100)===99);
check(P::coverage(0,0)===100);
check(P::flow(PHP_INT_MAX,PHP_INT_MAX,10,0)['demand']===PHP_INT_MAX);
check(rejects(fn()=>P::flow(0,PHP_INT_MAX,200,0)));
foreach ([[-1,1,1,0],[1,-1,1,0],[1,1,0,0],[1,1,201,0],[1,1,1,-1],[1,1,1,100]] as $args) { check(rejects(fn()=>P::flow(...$args))); }
$stock=F::STOCK; $carry=array_fill_keys(P::RESOURCES,0);
$r=P::settle($stock,$carry,1,1,10,35,100,100);
check($r['crew_after']===0 && $r['enforcer_after']===99 && $r['flows']['RES-006']['used']===1);
$stock['RES-003']=20; $stock['RES-004']=3; $stock['RES-005']=100; $stock['RES-006']=10;
$r=P::settle($stock,$carry,1,1,5,35,100,100);
check($r['flows']['RES-005']['carry_after']===50 && $r['crew_after']===50 && $r['enforcer_after']===96);
$r=P::settle($stock,$carry,1,1,5,7,100,100);
check($r['scores']['compensation']===20 && $r['crew_after']===20);
$r=P::flow(0,10,10,0); $next=P::flow(100,10,1,$r['carry_after']);
check($r['shortage']===10 && $next['used']===1 && $next['shortage']===0);
check(rejects(fn()=>P::settle($stock,$carry,1,1,5,0,100,100)));
echo "PASS: $n consumption and morale assertions\n";
