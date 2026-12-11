<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','RewardFixture','ScoutPolicy','ScoutFixture','IncomePolicy','IncomeFixture','ProductionPolicy','ProductionFixture','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\ProductionPolicy as P;
use App\Domain\Empire\ProductionFixture as F;
use App\Domain\Empire\EmpireFixture as E;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Production check failed at '.$n); } ++$n; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (DomainException) { return true; } }
for ($e=0;$e<=100;$e++) { for ($h=0;$h<=100;$h++) { $t=1+($e*7+$h)%200; $q=intdiv($e*$t*$h,100); check(P::settle(200,10,$e,$h,$t)===['turns'=>200-$t,'produced'=>$q,'goods'=>10+$q]); } }
check(P::settle(1,0,PHP_INT_MAX,100,1)['goods']===PHP_INT_MAX);
check(P::settle(200,0,PHP_INT_MAX,0,200)['goods']===0);
check(P::settle(1,0,1,50,1)['produced']===0 && P::settle(2,0,1,50,2)['produced']===1);
foreach ([[1,0,-1,100,1],[1,0,1,-1,1],[1,0,1,101,1],[1,0,1,100,0],[200,0,1,100,201],[201,0,1,100,1],[0,0,1,100,1],[1,-1,1,100,1],[2,0,PHP_INT_MAX,100,2],[1,PHP_INT_MAX,1,100,1]] as $a) { check(rejects(fn()=>P::settle(...$a))); }
$m=F::manifest(); check($m->live_activation===false && $m->production->historicalRounding===null && $m->income->eligibleActions===['scout','produce']);
check(\App\Domain\Empire\IncomeFixture::manifest()->income->eligibleActions===['scout']);
$initial=[]; foreach (['RES-001'=>10000,'RES-002'=>0]+E::STOCK as $k=>$v) { $initial[$k]=[0,$v,$v]; }
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$events=[event(1,'initialize',0,0,0),event(2,'ordinary_turns',6000,0,6000,10),event(3,'produce',6001,6000,6000)];
$stock=E::STOCK;$stock['RES-006']=6;
$deltas=[1=>$initial,2=>['RES-002'=>[0,20,20]],3=>['RES-001'=>[10000,10813,813],'RES-002'=>[20,15,-5],'RES-006'=>[1,6,5]]];
$q=['request_id'=>'produce-request-01','requested_revision'=>1,'result_revision'=>2,'occurred_epoch'=>6001,'spent_turns'=>5,'pre_enforcers'=>1,'pre_morale'=>100,'rate_hundredths'=>100,'produced'=>5,'pre_crew'=>1,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>1250,'crew_share_cents'=>437,'retained_cents'=>813,'cash_before'=>10000,'cash_after'=>10813];
$state=['revision'=>2,'cash_cents'=>10813,'turns'=>15,'turn_boundary'=>6000,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$a=[0,10000,$state,$stock,$events,$deltas,[],true,[],true,[],true,[3=>$q],true];
L::verify(...$a);check(true);
foreach (array_keys($q) as $key) { $b=$a; $b[12][3][$key]=$key==='request_id'?'bad':$q[$key]+1; check(rejects(fn()=>L::verify(...$b))); }
$b=$a;$b[13]=false;check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[12]=[];check(rejects(fn()=>L::verify(...$b)));
$b=$a;$b[12][4]=$q;check(rejects(fn()=>L::verify(...$b)));
$b=$a;unset($b[5][3]['RES-006']);check(rejects(fn()=>L::verify(...$b)));
$b=$a;++$b[3]['RES-006'];check(rejects(fn()=>L::verify(...$b)));
$b=$a;++$b[2]['cash_cents'];check(rejects(fn()=>L::verify(...$b)));
echo "PASS: $n production and ledger assertions\n";
