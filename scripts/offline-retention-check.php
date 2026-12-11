<?php
declare(strict_types=1);
foreach (['CheckedAmount','EmpireFixture','RewardPolicy','ConsumptionPolicy','RetentionPolicy'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\RetentionPolicy as P;
use App\Domain\Empire\EmpireFixture as F;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Retention check failed at '.$n); } ++$n; }
function rejects(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
for ($i=0;$i<=1000;$i++) { for ($h=0;$h<=100;$h++) { $d=P::departures($i,$h); check($d===intdiv($i*500*max(0,70-$h),700000) && $d<=intdiv($i,20)); } }
foreach ([0,1,35,69,70,100] as $h) { $d=P::departures(PHP_INT_MAX,$h); check($d>=0 && $d<=intdiv(PHP_INT_MAX,20)); }
foreach ([0,43199,43200,86399,86400] as $t) { check(P::slot(10,100000,$t+10)===intdiv($t,43200)); }
foreach ([[-1,100000,0],[10,10,10],[10,100000,9],[10,100000,100000]] as $a) { check(rejects(fn()=>P::slot(...$a))); }
foreach ([[-1,0],[1,-1],[1,101]] as $a) { check(rejects(fn()=>P::departures(...$a))); }
foreach ([null,'medicine','recovery','unknown','fair-pay'] as $p) { check(!P::recoveryAllowed($p)); }
$s=F::STOCK; $s['RES-003']=1000; $s['RES-004']=100; $s['RES-005']=9500; $s['RES-006']=950; $s['RES-007']=95; $s['RES-010']=95;
$r=P::settle($s,35,0,0);
check($r['crew_departed']===50 && $r['enforcers_departed']===5 && $r['crew_after']===950 && $r['enforcers_after']===95);
check($r['crew_morale_after']===100 && $r['enforcer_morale_after']===100);
$r=P::settle($s,7,70,100); check($r['crew_departed']===0 && $r['enforcers_departed']===0 && $r['crew_morale_after']===20);
check(P::departures(19,0)===0 && P::departures(20,0)===1);
echo "PASS: $n retention and recovery assertions\n";
