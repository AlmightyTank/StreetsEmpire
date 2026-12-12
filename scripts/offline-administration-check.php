<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Alliance/AlliancePolicy.php';
require __DIR__.'/../app/Domain/Alliance/AdministrationPolicy.php';
use App\Domain\Alliance\AdministrationPolicy as P;
$n=0;
function checkAdmin(bool $ok): void { global $n; ++$n; if (!$ok) { throw new RuntimeException('Assertion '.$n); } }
function deniedAdmin(callable $f): bool { try {$f();return false;}catch(DomainException){return true;} }
foreach ([-1,0,1,2,3] as $actor) foreach ([-1,0,1,2,3] as $founder) foreach ([false,true] as $member) {
 $role=$actor>0 && $founder>0 && $member?($actor===$founder?'founder':'member'):null;
 checkAdmin(P::role($actor,$founder,$member)===$role);
 foreach (['view_roster','issue_invitation','cancel_invitation','remove_member','leave','transfer','succession','dissolve','delegate',''] as $action) {
  $expected=match($action){'view_roster'=>$role!==null,'issue_invitation','cancel_invitation','remove_member'=>$role==='founder','leave'=>$role==='member',default=>false};
  checkAdmin(P::allows($action,$role)===$expected);
 }
 foreach ([-1,0,1,2,3] as $target) foreach ([false,true] as $targetMember) foreach ([-1,0,1,PHP_INT_MAX-1,PHP_INT_MAX] as $rev) {
  checkAdmin(P::removalAllowed($actor,$target,$founder,$member,$targetMember,$rev)===($role==='founder' && $target>0 && $target!==$actor && $targetMember && $rev>=0 && $rev<PHP_INT_MAX));
 }
}
$a=['id'=>8,'round_id'=>1,'alliance_id'=>10,'actor_id'=>1,'target_id'=>2,'round_revision'=>2,'alliance_revision'=>1,'actor_revision'=>0,'target_revision'=>0,'joined_event_id'=>11,'removal_event_id'=>12,'occurred_epoch'=>102,'action'=>'remove_member','request_id'=>'admin-request-01'];
$j=['id'=>11,'round_id'=>1,'alliance_id'=>10,'empire_id'=>2,'revision'=>1,'round_revision'=>2,'empire_revision'=>0,'occurred_epoch'=>101,'kind'=>'fixture_join'];
$d=array_replace($j,['id'=>12,'revision'=>2,'occurred_epoch'=>102,'kind'=>'fixture_remove','request_id'=>'admin-removal-event-8']);
$view=P::project(1,1,1,$a,$j,$d,100,200);
checkAdmin($view!==null && !$view['gameplay_allowed'] && $view===P::project(1,2,1,$a,$j,$d,100,200));
checkAdmin(P::project(1,3,1,$a,$j,$d,100,200)===null);
checkAdmin(deniedAdmin(fn()=>P::project(2,1,1,$a,$j,$d,100,200)));
foreach (array_keys($a) as $key) { $bad=$a;unset($bad[$key]);checkAdmin(deniedAdmin(fn()=>P::project(1,1,1,$bad,$j,$d,100,200))); }
foreach (['actor_id'=>2,'target_id'=>1,'alliance_revision'=>PHP_INT_MAX,'round_revision'=>1,'target_revision'=>1,'joined_event_id'=>12,'removal_event_id'=>11,'occurred_epoch'=>200,'action'=>'transfer'] as $key=>$value) { $bad=$a;$bad[$key]=$value;checkAdmin(deniedAdmin(fn()=>P::project(1,1,1,$bad,$j,$d,100,200))); }
foreach (['round_id'=>2,'alliance_id'=>11,'empire_id'=>1,'revision'=>3,'round_revision'=>3,'empire_revision'=>1,'occurred_epoch'=>101,'kind'=>'fixture_leave','request_id'=>'admin-removal-event-9'] as $key=>$value) { $bad=$d;$bad[$key]=$value;checkAdmin(deniedAdmin(fn()=>P::project(1,1,1,$a,$j,$bad,100,200))); }
$root=['id'=>10,'round_id'=>1,'alliance_id'=>10,'revision'=>0,'round_sequence'=>0,'round_revision'=>2,'empire_id'=>1,'empire_revision'=>0,'occurred_epoch'=>100,'kind'=>'fixture_create','request_id'=>'admin-create-001'];
$join=$j+['round_sequence'=>1,'request_id'=>'admin-joining-01'];$removal=$d+['round_sequence'=>2];
$state=\App\Domain\Alliance\AlliancePolicy::reconcileRound(1,[$root,$join,$removal],100,200);
checkAdmin($state['active_memberships']===[1=>10] && $state['alliances'][10]['revision']===2);
checkAdmin(\App\Domain\Alliance\AlliancePolicy::memberView(1,10,2,[$root,$join,$removal],100,200)===null);
checkAdmin(\App\Domain\Alliance\AlliancePolicy::memberView(1,10,2,[$root,$join],100,200)!==null);
$bad=$removal;$bad['empire_id']=1;checkAdmin(deniedAdmin(fn()=>\App\Domain\Alliance\AlliancePolicy::reconcileRound(1,[$root,$join,$bad],100,200)));
echo "PASS: $n administration assertions\n";
