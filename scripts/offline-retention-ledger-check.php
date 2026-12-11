<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','IncomePolicy','ConsumptionPolicy','RetentionPolicy','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\ScoutPolicy as S;
use App\Domain\Empire\IncomePolicy as I;
use App\Domain\Empire\ConsumptionPolicy as C;
use App\Domain\Empire\RetentionPolicy as R;
use App\Domain\Empire\LedgerAudit as L;
$n=0;
function check(bool $ok): void { global $n; if (!$ok) { throw new RuntimeException('Retention ledger check failed at '.$n); } ++$n; }
function rejects(array $a): bool { try { L::verify(...$a); return false; } catch (DomainException) { return true; } }
function event(int $id,string $kind,int $time,int $from,int $to,int $intervals=0): array { return ['id'=>$id,'revision'=>$id-1,'kind'=>$kind,'occurred_epoch'=>$time,'boundary_before'=>$from,'boundary_after'=>$to,'intervals'=>$intervals,'discarded_turns'=>0]; }
$stock=F::STOCK;$initial=[];foreach (['RES-001'=>10000,'RES-002'=>0]+$stock as $k=>$v) { $initial[$k]=[0,$v,$v]; }
$events=[event(1,'initialize',0,0,0),event(2,'ordinary_turns',60000,0,60000,100),event(3,'scout',60001,60000,60000),event(4,'consume',60001,60000,60000),event(5,'depart',60002,60000,60000)];
$seed=str_repeat('a',64);$draw=S::recruit('ACT-001',200,$seed);$income=I::settle(10000,1,200,35);
$scouts=[3=>['request_id'=>'scout-request-0001','district'=>'ACT-001','seed'=>$seed,'requested_revision'=>1,'result_revision'=>2,'occurred_epoch'=>60001,'spent_turns'=>200,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']]];
$incomes=[3=>['pre_crew'=>1,'spent_turns'=>200,'payout_percent'=>35,'rate_cents'=>250,'gross_cents'=>$income['gross'],'crew_share_cents'=>$income['crew_share'],'retained_cents'=>$income['retained'],'cash_before'=>10000,'cash_after'=>$income['cash']]];
$deltas=[1=>$initial,2=>['RES-002'=>[0,200,200]],3=>['RES-001'=>[10000,$income['cash'],$income['retained']],'RES-002'=>[200,0,-200]]];
foreach (['RES-003'=>$draw['crew'],'RES-004'=>$draw['enforcers']] as $asset=>$v) { $deltas[3][$asset]=[$stock[$asset],$stock[$asset]+$v,$v];$stock[$asset]+=$v; }
$c=C::settle($stock,array_fill_keys(C::RESOURCES,0),1,1,200,35,100,100);
foreach ($c['flows'] as $asset=>$f) { $deltas[4][$asset]=[$stock[$asset],$f['stock_after'],-$f['used']];$stock[$asset]=$f['stock_after']; }
$consumptions=[4=>['action_event_id'=>3,'result_revision'=>3,'payload'=>$c]];
$r=R::settle($stock,35,$c['crew_after'],$c['enforcer_after']);
foreach (['RES-003'=>$r['crew_after'],'RES-004'=>$r['enforcers_after']] as $asset=>$v) { $deltas[5][$asset]=[$stock[$asset],$v,$v-$stock[$asset]];$stock[$asset]=$v; }
$departures=[5=>['activity_event_id'=>4,'checkpoint_slot'=>1,'requested_revision'=>3,'result_revision'=>4,'payload'=>$r]];
$state=['revision'=>4,'cash_cents'=>$income['cash'],'turns'=>0,'turn_boundary'=>60000,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>$r['crew_morale_after'],'enforcer_morale'=>$r['enforcer_morale_after']];
$a=[0,150000,$state,$stock,$events,$deltas,[],true,$scouts,true,$incomes,true,[],true,$consumptions,true,$departures,true];
L::verify(...$a);check(true);check($r['crew_departed']>0);
foreach (['activity_event_id','checkpoint_slot','requested_revision','result_revision'] as $k) { $b=$a;++$b[16][5][$k];check(rejects($b)); }
foreach ($r as $k=>$v) { if (is_int($v)) { $b=$a;++$b[16][5]['payload'][$k];check(rejects($b)); } }
$b=$a;$b[17]=false;check(rejects($b));
$b=$a;$b[16]=[];check(rejects($b));
$b=$a;$b[16][99]=$departures[5];check(rejects($b));
$b=$a;unset($b[5][5]['RES-003']);check(rejects($b));
$b=$a;++$b[3]['RES-003'];check(rejects($b));
$b=$a;++$b[2]['crew_morale'];check(rejects($b));
$b=$a;$b[4][4]['occurred_epoch']=86400;$b[16][5]['checkpoint_slot']=2;check(rejects($b));
$b=$a;$b[4][]=event(6,'depart',60003,60000,60000);$b[16][6]=['activity_event_id'=>4,'checkpoint_slot'=>1,'requested_revision'=>4,'result_revision'=>5,'payload'=>R::settle($stock,35,$state['crew_morale'],$state['enforcer_morale'])];check(rejects($b));
$before=$a;array_pop($before[4]);unset($before[5][5]);$before[16]=[];$before[17]=false;$before[2]['revision']=3;$before[2]['crew_morale']=$c['crew_after'];$before[2]['enforcer_morale']=$c['enforcer_after'];$before[3]['RES-003']=$r['crew_before'];$before[3]['RES-004']=$r['enforcers_before'];L::verify(...$before);check(true);
echo "PASS: $n retention ledger assertions\n";
