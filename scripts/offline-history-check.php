<?php
declare(strict_types=1);
// Reuse funded settlement and participation replay, keeping assertion counts separate.
ob_start();require __DIR__.'/offline-participation-check.php';ob_end_clean();
require __DIR__.'/../app/Domain/Competition/EncounterHistoryPolicy.php';
use App\Domain\Competition\EncounterHistoryPolicy as H;
use App\Domain\Competition\EncounterFixture as EF;
use App\Domain\Competition\SkirmishFixture as SF;
$n=0;
$e=['id'=>7,'round_id'=>1,'actor_empire_id'=>1,'target_empire_id'=>2,'actor_revision'=>4,'target_revision'=>5,'occurred_epoch'=>100,'turn_cost_reference'=>2,'turns_charged'=>0,'category'=>'PVP-001','competition_hash'=>EF::hash(),'economy_hash'=>EF::manifest()->economyHash,'record_status'=>'UNSETTLED','request_id'=>'private'];
$o=['round_id'=>1,'empire_id'=>1,'event_id'=>10,'encounter_id'=>7,'target_empire_id'=>2,'target_revision'=>5,'requested_revision'=>4,'result_revision'=>5,'occurred_epoch'=>101,'turn_cost'=>2,'participation_version'=>1,'resolution_hash'=>SF::hash(),'outcome'=>'TEST_NO_EFFECT','turn_before'=>200,'turn_after'=>198,'participation_payload'=>'private'];
$in=H::project(1,2,$e,$o,5,5,0,5000,101,'ACTIVE');$out=H::project(1,1,$e,$o,5,5,0,5000,101,'ACTIVE');
check($in['direction']==='incoming' && $in['opponent_empire_id']===1 && $out['direction']==='outgoing' && $out['opponent_empire_id']===2);
check(array_keys($in)===['encounter_id','direction','opponent_empire_id','category','occurred_epoch','actor_revision','target_revision','status','outcome_reference','settlement_allowed','counterattack_allowed']);
check(array_keys($in['outcome_reference'])===['event_id','result_revision','occurred_epoch','resolution_hash','outcome','participation_version']);
check(!$in['counterattack_allowed'] && !$in['settlement_allowed']);
foreach ([0,3] as $viewer) { check(rejects(fn()=>H::project(1,$viewer,$e,$o,5,5,0,5000,101,'ACTIVE'))); }
check(rejects(fn()=>H::project(2,2,$e,$o,5,5,0,5000,101,'ACTIVE')));
foreach (['id'=>0,'round_id'=>2,'actor_empire_id'=>2,'target_empire_id'=>1,'actor_revision'=>-1,'target_revision'=>-1,'occurred_epoch'=>102,'turn_cost_reference'=>1,'turns_charged'=>2,'category'=>'bad','competition_hash'=>'bad','economy_hash'=>'bad','record_status'=>'STALE'] as $k=>$v) { $b=$e;$b[$k]=$v;check(rejects(fn()=>H::project(1,2,$b,$o,5,5,0,5000,101,'ACTIVE'))); }
foreach (['round_id'=>2,'empire_id'=>2,'event_id'=>0,'encounter_id'=>8,'target_empire_id'=>1,'target_revision'=>6,'requested_revision'=>3,'result_revision'=>6,'occurred_epoch'=>99,'turn_cost'=>1,'participation_version'=>2,'resolution_hash'=>'bad','outcome'=>'WIN'] as $k=>$v) { $b=$o;$b[$k]=$v;check(rejects(fn()=>H::project(1,2,$e,$b,5,5,0,5000,101,'ACTIVE'))); }
$legacy=$o;$legacy['participation_version']=0;check(H::project(1,2,$e,$legacy,5,5,0,5000,101,'ACTIVE')['outcome_reference']['participation_version']===0);
check(H::project(1,2,$e,null,4,5,0,5000,101,'ACTIVE')['status']==='UNSETTLED');
check(H::project(1,2,$e,null,5,5,0,5000,101,'ACTIVE')['status']==='STALE');
check(H::project(1,2,$e,null,4,5,0,5000,5000,'CLOSING')['status']==='EXPIRED');
check(H::project(1,2,$e,$o,6,7,0,5000,5000,'FINALIZED')['status']==='TEST_SETTLED');
foreach ([101,699,700,1299,1300,1301,4999] as $time) {
    $item=H::project(1,2,$e,$o,6,7,0,5000,$time,'ACTIVE');$r=H::counterReference($item,7,6,7,6,true);
    check($r!==null && $r['historical_reset_approx_seconds']===[600,1200] && $r['exact_reset_seconds']===null && $r['eligibility']===null && !$r['counterattack_allowed']);
}
check(H::counterReference($in,5,5,4,5,true)===null);check(H::counterReference($in,5,5,5,4,true)===null);check(H::counterReference($in,5,5,5,5,false)===null);check(H::counterReference($out,5,5,5,5,true)===null);
check(H::counterReference(H::project(1,2,$e,null,4,5,0,5000,101,'ACTIVE'),5,4,5,4,true)===null);
foreach (H::DIRECTIONS as $direction) { for ($limit=1;$limit<=25;$limit++) { for ($count=0;$count<=100;$count++) {
    $items=[];for ($i=1;$i<=$count;$i++) { $item=$i%2===0?$in:$out;$item['encounter_id']=$i*2;if ($direction==='all'||$item['direction']===$direction) { $items[]=$item; } }
    $after=0;$seen=[];
    do { $window=array_slice(array_values(array_filter($items,fn($v)=>$v['encounter_id']>$after)),0,$limit+1);$page=H::page($window,$after,$limit,$direction);check(count($page['items'])<=$limit && !$page['counterattack_allowed']);$seen=array_merge($seen,$page['items']);if ($page['next_after']!==null) { check($page['next_after']>$after && $page['next_after']===end($page['items'])['encounter_id']);$after=$page['next_after']; } } while ($page['next_after']!==null);
    check($seen===$items);
} } }
foreach ([[-1,1,'all'],[0,0,'all'],[0,26,'all'],[0,1,'bad']] as [$after,$limit,$direction]) { check(!H::validPage($after,$limit,$direction));check(rejects(fn()=>H::page([],$after,$limit,$direction))); }
check(rejects(fn()=>H::page([$in,$in],0,2,'all')));check(rejects(fn()=>H::page([$in],7,2,'all')));check(rejects(fn()=>H::page([$in],0,2,'outgoing')));check(rejects(fn()=>H::page([$in,$in,$in],0,1,'all')));
echo "PASS: $n history and counter-reference assertions (prior settlement fixtures replayed separately)\n";
