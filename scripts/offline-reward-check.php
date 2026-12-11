<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Empire/RewardPolicy.php';
use App\Domain\Empire\RewardPolicy as P;
$n=0;
function check(bool $ok,string $name): void { global $n; if (!$ok) { throw new RuntimeException('FAIL: '.$name); } ++$n; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (DomainException) { return true; } }
foreach ([[0,21599,21599,0,90000,false],[0,21600,21600,0,90000,true],[null,21600,21600,0,90000,false],[21601,21600,21600,0,90000,false],[0,21600,21599,0,90000,false],[0,21600,90000,0,90000,false],[0,21600,21600,21601,90000,false],[-1,21600,21600,0,90000,false],[0,21600,21600,0,P::MAX_EPOCH+1,false]] as [$previous,$login,$now,$start,$end,$want]) { check(P::inactive($previous,$login,$now,$start,$end)===$want,'inactivity boundary'); }
foreach (['inactivity'=>6,'poll'=>5] as $kind=>$nominal) {
    for ($balance=0;$balance<=200;$balance++) {
        $r=P::grant($balance,$kind);
        check($r['nominal']===$nominal && $r['granted']+$r['discarded']===$nominal && $r['balance']===$balance+$r['granted'] && $r['balance']<=200 && $r['discarded']>=0 && $r['granted']>=0,'reward conservation');
    }
}
check(rejects(fn()=>P::grant(201,'poll')),'over-cap blocked');
check(rejects(fn()=>P::grant(-1,'poll')),'negative blocked');
check(rejects(fn()=>P::grant(100,'other')),'unknown kind');
foreach ([-1,0,1,35,99,100,101] as $p) { check(P::validPayout($p)===($p>=1&&$p<=99),'payout bounds'); }
foreach (['A','B','a','C',''] as $choice) { check(P::validChoice($choice)===in_array($choice,['A','B'],true),'poll choice'); }
foreach (['abcdefghijklmnop','short',str_repeat('a',64),str_repeat('a',65),'abcdefghijklmn/p'] as $i=>$request) { check(P::validRequest($request)===in_array($i,[0,2],true),'request identity'); }
for ($gross=0;$gross<1000;$gross++) {
    $p=1+$gross%99; $s=P::split($gross,$p);
    check($s['crew']===intdiv($gross*$p,100) && $s['crew']+$s['retained']===$gross,'payout conservation');
}
foreach ([1,35,99] as $p) { $s=P::split(PHP_INT_MAX,$p); check($s['crew']>=0&&$s['retained']>=0&&$s['crew']+$s['retained']===PHP_INT_MAX,'max integer conservation'); }
check(rejects(fn()=>P::split(-1,35)),'negative gross');
check(rejects(fn()=>P::split(100,100)),'invalid payout split');
echo "PASS: $n reward/payout assertions\n";
