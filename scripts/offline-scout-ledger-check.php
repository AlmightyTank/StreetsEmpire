<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\ScoutPolicy as S;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Scout ledger regression failed'); } ++$n; }
function rejected(array $a): bool { try { L::verify(...$a); return false; } catch (DomainException) { return true; } }
function event(int $id,string $kind,int $now,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$seed=str_repeat('a',64); $draw=S::recruit('ACT-001',5,$seed);
$initial=[]; foreach (['RES-001'=>10000,'RES-002'=>0]+F::STOCK as $k=>$v) { $initial[$k]=[0,$v,$v]; }
$state=['revision'=>3,'cash_cents'=>10000,'turns'=>2,'turn_boundary'=>600,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$stock=F::STOCK; $stock['RES-003']+=$draw['crew']; $stock['RES-004']+=$draw['enforcers'];
$events=[event(1,'initialize',0,0,0),event(2,'ordinary_turns',600,0,600,1),event(3,'reward_poll',601,600,600),event(4,'scout',602,600,600)];
$deltas=[1=>$initial,2=>['RES-002'=>[0,2,2]],3=>['RES-002'=>[2,7,5]],4=>['RES-002'=>[7,2,-5],'RES-003'=>[1,$stock['RES-003'],$draw['crew']],'RES-004'=>[1,$stock['RES-004'],$draw['enforcers']]]];
$receipts=[3=>['request_id'=>'poll-request-00001','kind'=>'poll','payload'=>'A','requested_revision'=>1,'result_revision'=>2,'occurred_epoch'=>601,'eligible_epoch'=>601,'login_event_id'=>null,'turn_before'=>2,'turn_after'=>7,'nominal'=>5,'granted'=>5,'discarded'=>0,'payout_before'=>35,'payout_after'=>35]];
$scouts=[4=>['request_id'=>'scout-request-0001','district'=>'ACT-001','seed'=>$seed,'requested_revision'=>2,'result_revision'=>3,'occurred_epoch'=>602,'spent_turns'=>5,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']]];
$a=[0,1000,$state,$stock,$events,$deltas,$receipts,true,$scouts,true];
L::verify(...$a); check(true);
$b=$a;$b[9]=false;check(rejected($b));
$b=$a;$b[8][4]['crew_recruited']++;check(rejected($b));
$b=$a;$b[8][4]['request_id']=$receipts[3]['request_id'];check(rejected($b));
$b=$a;unset($b[5][4]['RES-004']);check(rejected($b));
$b=$a;$b[2]['turns']++;check(rejected($b));
$b=$a;$b[3]['RES-003']++;check(rejected($b));
$b=$a;$b[8][4]['spent_turns']=8;check(rejected($b));
$b=$a;$b[8][5]=$scouts[4];check(rejected($b));
$b=$a;$b[8]=[];check(rejected($b));
echo "PASS: $n mixed scouting ledger assertions\n";
