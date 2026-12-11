<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok,string $name): void { global $n; if (!$ok) { throw new RuntimeException('FAIL: '.$name); } ++$n; }
function verify(array $v): void { L::verify(...$v); }
function rejected(array $v): bool { try { verify($v); return false; } catch (DomainException $e) { return true; } }
function event(int $id,int $rev,string $kind,int $now,int $from,int $to,int $intervals=0,int $discard=0): array { return ['id'=>$id,'revision'=>$rev,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>$discard]; }
function receipt(string $kind,string $payload,int $rev,int $now,int $before,int $after,int $nominal,int $discard,int $payBefore,int $payAfter,?int $login=null): array { return ['request_id'=>'request-0000000'.$rev,'kind'=>$kind,'payload'=>$payload,'requested_revision'=>$rev-1,'result_revision'=>$rev,'occurred_epoch'=>$now,'eligible_epoch'=>$now,'login_event_id'=>$login,'turn_before'=>$before,'turn_after'=>$after,'nominal'=>$nominal,'granted'=>$after-$before,'discarded'=>$discard,'payout_before'=>$payBefore,'payout_after'=>$payAfter]; }
$state=['revision'=>0,'cash_cents'=>10000,'turns'=>0,'turn_boundary'=>0,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$initial=[]; foreach (['RES-001'=>10000,'RES-002'=>0]+F::STOCK as $k=>$v) { $initial[$k]=[0,$v,$v]; }
$base=[0,100000,$state,F::STOCK,[event(1,0,'initialize',0,0,0)],[1=>$initial],[],true];
verify($base); check(true,'initial ledger');
$v=$base; $v[4][]=event(2,1,'ordinary_turns',60000,0,60000,100,0); $v[5][2]=['RES-002'=>[0,200,200]]; $v[2]['turns']=200; $v[2]['turn_boundary']=60000; $v[2]['revision']=1;
$v[4][]=event(3,2,'reward_poll',60001,60000,60000); $v[5][3]=['RES-002'=>[200,200,0]]; $v[6][3]=receipt('poll','A',2,60001,200,200,5,5,35,35); $v[2]['revision']=2;
$v[4][]=event(4,3,'payout_preference',60002,60000,60000); $v[6][4]=receipt('payout','40',3,60002,200,200,0,0,35,40); $v[2]['revision']=3; $v[2]['payout_percent']=40;
verify($v); check(true,'full-cap reward and payout');
$bad=$v; $bad[2]['cash_cents']++; check(rejected($bad),'cash divergence');
$bad=$v; $bad[2]['turns']--; check(rejected($bad),'turn divergence');
$bad=$v; $bad[2]['payout_percent']--; check(rejected($bad),'payout divergence');
$bad=$v; $bad[3]['RES-005']++; check(rejected($bad),'inventory divergence');
$bad=$v; unset($bad[5][2]); check(rejected($bad),'missing ordinary delta');
$bad=$v; $bad[5][2]['RES-002'][2]=199; check(rejected($bad),'bad delta');
$bad=$v; $bad[5][99]=[]; check(rejected($bad),'orphan delta');
$bad=$v; $bad[6][99]=$bad[6][3]; check(rejected($bad),'orphan receipt');
$bad=$v; unset($bad[6][3]); check(rejected($bad),'missing receipt');
$bad=$v; $bad[6][3]['discarded']=0; check(rejected($bad),'bad discard');
$bad=$v; $bad[6][4]['request_id']=$bad[6][3]['request_id']; check(rejected($bad),'duplicate request');
$bad=$v; $bad[4][3]['revision']=9; check(rejected($bad),'revision gap');
$bad=$v; $bad[4][3]['occurred_epoch']=100000; check(rejected($bad),'close fence');
$bad=$v; $bad[4][3]['occurred_epoch']=59999; check(rejected($bad),'clock regression');
$bad=$v; $bad[7]=false; check(rejected($bad),'fixture isolation');
$bad=$v; $bad[5][4]=['RES-001'=>[10000,10001,1]]; check(rejected($bad),'payout cannot mint');
$bad=$v; $bad[4][]=event(5,4,'reward_poll',60003,60000,60000); $bad[5][5]=['RES-002'=>[200,200,0]]; $bad[6][5]=receipt('poll','B',4,60003,200,200,5,5,40,40); $bad[2]['revision']=4; check(rejected($bad),'duplicate poll');
for ($i=1;$i<=1000;$i++) { $x=$base; $now=600*$i; $x[1]=$now+1; $turn=min(200,2*$i); $x[4][]=event(2,1,'ordinary_turns',$now,0,$now,$i,2*$i-$turn); $x[5][2]=['RES-002'=>[0,$turn,$turn]]; $x[2]['revision']=1; $x[2]['turns']=$turn; $x[2]['turn_boundary']=$now; verify($x); check(true,'ordinary replay'); }
echo "PASS: $n ledger integration assertions\n";
