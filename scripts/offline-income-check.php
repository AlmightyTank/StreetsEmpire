<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\IncomePolicy as I;
use App\Domain\Empire\IncomeFixture as F;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Empire\EmpireFixture as E;
use App\Domain\Empire\ScoutPolicy as S;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Income check failed at '.$n); } ++$n; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (DomainException) { return true; } }
for ($crew=0;$crew<=100;$crew++) { for ($p=1;$p<=99;$p++) { $t=1+($crew*7+$p)%200; $g=$crew*$t*250; $r=I::settle(10000,$crew,$t,$p); check($r===['gross'=>$g,'crew_share'=>intdiv($g*$p,100),'retained'=>$g-intdiv($g*$p,100),'cash'=>10000+$g-intdiv($g*$p,100)]); } }
check(I::settle(10000,1,1,35)===['gross'=>250,'crew_share'=>87,'retained'=>163,'cash'=>10163]);
check(I::settle(PHP_INT_MAX,0,200,99)['cash']===PHP_INT_MAX);
foreach ([[0,-1,1,35],[0,1,0,35],[0,1,201,35],[0,1,1,0],[0,1,1,100],[-1,1,1,35],[0,PHP_INT_MAX,1,35],[PHP_INT_MAX,1,1,35]] as $args) { check(rejects(fn()=>I::settle(...$args))); }
$m=F::manifest(); check($m->live_activation===false && $m->scouting->incomeEnabled===true && $m->income->fairPayPolicy===null);
check(\App\Domain\Empire\ScoutFixture::manifest()->scouting->incomeEnabled===false);
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$stock=E::STOCK; $initial=[]; foreach (['RES-001'=>10000,'RES-002'=>0]+$stock as $k=>$v) { $initial[$k]=[0,$v,$v]; }
$events=[event(1,'initialize',0,0,0),event(2,'ordinary_turns',6000,0,6000,10)];
$deltas=[1=>$initial,2=>['RES-002'=>[0,20,20]]]; $receipts=[];$scouts=[];$incomes=[];$cash=10000;$turns=20;$payout=35;
foreach ([3,5] as $id) {
    if ($id===5) {
        $events[]=event(4,'payout_preference',6004,6000,6000);
        $receipts[4]=['request_id'=>'payout-request-01','kind'=>'payout','payload'=>'60','requested_revision'=>2,'result_revision'=>3,'occurred_epoch'=>6004,'eligible_epoch'=>6004,'login_event_id'=>null,'turn_before'=>$turns,'turn_after'=>$turns,'nominal'=>0,'granted'=>0,'discarded'=>0,'payout_before'=>35,'payout_after'=>60]; $payout=60;
    }
    $seed=hash('sha256',(string)$id); $draw=S::recruit('ACT-001',5,$seed); $r=I::settle($cash,$stock['RES-003'],5,$payout);
    $events[]=event($id,'scout',6000+$id,6000,6000);
    $scouts[$id]=['request_id'=>'scout-request-000'.$id,'district'=>'ACT-001','seed'=>$seed,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>6000+$id,'spent_turns'=>5,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']];
    $incomes[$id]=['pre_crew'=>$stock['RES-003'],'spent_turns'=>5,'payout_percent'=>$payout,'rate_cents'=>250,'gross_cents'=>$r['gross'],'crew_share_cents'=>$r['crew_share'],'retained_cents'=>$r['retained'],'cash_before'=>$cash,'cash_after'=>$r['cash']];
    $deltas[$id]=['RES-001'=>[$cash,$r['cash'],$r['retained']],'RES-002'=>[$turns,$turns-5,-5],'RES-003'=>[$stock['RES-003'],$stock['RES-003']+$draw['crew'],$draw['crew']],'RES-004'=>[$stock['RES-004'],$stock['RES-004']+$draw['enforcers'],$draw['enforcers']]];
    $cash=$r['cash']; $turns-=5;$stock['RES-003']+=$draw['crew'];$stock['RES-004']+=$draw['enforcers'];
}
$state=['revision'=>4,'cash_cents'=>$cash,'turns'=>$turns,'turn_boundary'=>6000,'payout_percent'=>$payout,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$a=[0,10000,$state,$stock,$events,$deltas,$receipts,true,$scouts,true,$incomes,true];
L::verify(...$a); check(true);
foreach (array_keys($incomes[3]) as $key) { $b=$a; ++$b[10][3][$key]; check(rejects(fn()=>L::verify(...$b))); }
$b=$a;unset($b[10][3]);check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[10][99]=$incomes[3];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[11]=false;check(rejects(fn()=>L::verify(...$b)));
$b=$a;unset($b[5][3]['RES-001']);check(rejects(fn()=>L::verify(...$b)));
$b=$a;++$b[2]['cash_cents'];check(rejects(fn()=>L::verify(...$b)));
echo "PASS: $n income and mixed ledger assertions\n";
