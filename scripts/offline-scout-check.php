<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','ScoutPolicy'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\ScoutPolicy as S;
$n=0;
function check(bool $ok,string $name): void { global $n; if (!$ok) { throw new RuntimeException('FAIL: '.$name); } ++$n; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (DomainException) { return true; } }
$seed=str_repeat('a',64); $district='ACT-001';
$draw=S::recruit($district,200,$seed);
check(count(S::DISTRICTS)===5,'five districts');
foreach (array_keys(S::DISTRICTS) as $id) { check(S::recruit($id,200,$seed)===$draw,'neutral synthetic district'); }
check(rejects(fn()=>S::recruit('ACT-006',1,$seed)),'unknown district');
check(rejects(fn()=>S::recruit($district,0,$seed)),'zero turns');
check(rejects(fn()=>S::recruit($district,201,$seed)),'oversize');
check(rejects(fn()=>S::recruit($district,1,'bad')),'invalid seed');
check(rejects(fn()=>S::settle(1,1,1,2,['crew'=>0,'enforcers'=>0])),'insufficient turns');
check(rejects(fn()=>S::settle(1,PHP_INT_MAX,1,1,['crew'=>1,'enforcers'=>0])),'overflow');
check(rejects(fn()=>S::settle(1,1,1,1,['crew'=>2,'enforcers'=>0])),'invalid draw');
$c=0;$e=0;
for ($i=0;$i<1000;$i++) {
    $s=hash('sha256',(string)$i); $r=S::recruit($district,200,$s);
    check($r===S::recruit($district,200,$s),'replay');
    check($r['crew']>=0 && $r['crew']<=200 && $r['enforcers']>=0 && $r['enforcers']<=200,'bounded recruitment');
    $after=S::settle(200,10,20,200,$r);
    check($after===['turns'=>0,'crew'=>10+$r['crew'],'enforcers'=>20+$r['enforcers']],'conservation');
    $c+=$r['crew'];$e+=$r['enforcers'];
}
check(abs($c/200000-.52)<.005,'crew distribution smoke');
check(abs($e/200000-.15)<.005,'enforcer distribution smoke');
echo "PASS: $n scouting assertions; crew=$c enforcers=$e trials=200000 per category\n";
