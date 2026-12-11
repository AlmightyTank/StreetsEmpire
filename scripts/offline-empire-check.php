<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Empire\EmpireFixture as F;
$count=0;
function check(bool $ok,string $name): void { global $count; if (!$ok) { throw new RuntimeException('FAIL: '.$name); } ++$count; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException $e) { return true; } }
check(A::add(1,2)===3,'add');
check(A::add(PHP_INT_MAX,0)===PHP_INT_MAX,'max add');
check(A::subtract(100,100)===0,'exact debit');
check(A::multiply(125000,2)===250000,'integer cents');
check(A::multiply(PHP_INT_MAX,0)===0,'zero multiplication');
foreach ([fn()=>A::add(PHP_INT_MAX,1),fn()=>A::add(-1,1),fn()=>A::subtract(0,1),fn()=>A::subtract(1,-1),fn()=>A::multiply(PHP_INT_MAX,2),fn()=>A::multiply(-1,0),fn()=>A::transfer(100,200,0),fn()=>A::transfer(1,PHP_INT_MAX,1)] as $f) { check(rejects($f),'invalid arithmetic'); }
check(A::transfer(100,200,37)===[63,237],'transfer');
for ($i=1;$i<=1000;$i++) {
    [$a,$b]=A::transfer(1000,2000,$i);
    check($a>=0 && $b>=0 && $a+$b===3000,'transfer conservation');
}
foreach ([[0,0,599,0,0,0],[0,0,600,2,600,0],[198,0,600,200,600,0],[199,0,1200,200,1200,3],[200,0,1200,200,1200,4],[0,0,60000,200,60000,0],[10,600,599,10,600,0],[0,100,701,2,700,0]] as [$bal,$boundary,$now,$expected,$last,$discard]) {
    $r=T::reconcile($bal,$boundary,$now);
    check($r['balance']===$expected && $r['boundary']===$last && $r['discarded']===$discard,'turn boundary');
}
$r=T::reconcile(200,0,1200);
check(T::reconcile(A::subtract($r['balance'],10),$r['boundary'],1200)['balance']===190,'no banked credit');
check(T::reconcile($r['balance'],$r['boundary'],1200)['granted']===0,'replay');
foreach ([[201,0,600],[-1,0,0],[0,-1,0],[0,0,-1],[0,0,T::MAX_EPOCH+1]] as $args) { check(rejects(fn()=>T::reconcile(...$args)),'unsupported turn state'); }
for ($i=0;$i<1000;$i++) {
    $balance=$i%201; $start=100; $mid=$start+$i*37; $end=$mid+$i*53;
    $first=T::reconcile($balance,$start,$mid); $second=T::reconcile($first['balance'],$first['boundary'],$end); $all=T::reconcile($balance,$start,$end);
    check($second['balance']===$all['balance'] && $second['boundary']===$all['boundary'] && $first['granted']+$second['granted']===$all['granted'] && $first['discarded']+$second['discarded']===$all['discarded'],'partition invariance');
}
$m=F::manifest();
check($m->live_activation===false && $m->targetEdition==='synthetic-only','fixture isolation');
check(count(F::STOCK)===11 && F::equipmentTotal(F::STOCK)===1,'inventory fixture');
check(!array_key_exists('RES-014',F::STOCK),'derived not stored');
check(rejects(fn()=>F::equipmentTotal(['RES-010'=>PHP_INT_MAX,'RES-011'=>1,'RES-012'=>0,'RES-013'=>0])),'equipment overflow');
echo "PASS: $count empire/turn assertions\n";
