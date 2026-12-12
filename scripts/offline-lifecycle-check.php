<?php
declare(strict_types=1);
foreach (['AlliancePolicy','InvitationPolicy','AdministrationPolicy','VisibilityPolicy','LifecyclePolicy'] as $class) { require __DIR__.'/../app/Domain/Alliance/'.$class.'.php'; }
use App\Domain\Alliance\LifecyclePolicy as P;
$n=0;
function hcheck(bool $ok): void { global $n;++$n;if (!$ok) { throw new RuntimeException('Assertion '.$n); } }
function hdenied(callable $f): bool { try {$f();return false;}catch(DomainException){return true;} }
function hevent(int $id,int $empire,string $kind,int $rev): array {
 return ['id'=>$id,'round_id'=>1,'alliance_id'=>10,'empire_id'=>$empire,'revision'=>$rev,'round_sequence'=>$rev,'round_revision'=>2,'empire_revision'=>0,'occurred_epoch'=>100+$rev,'kind'=>$kind,'request_id'=>'history-event-'.$id];
}
$events=[hevent(10,1,'fixture_create',0),hevent(11,2,'fixture_join',1),hevent(12,2,'fixture_leave',2),hevent(13,2,'fixture_join',3)];
$events[3]['request_id']='invite-accept-event-21';
$events[]=hevent(14,2,'fixture_remove',4);$events[4]['request_id']='admin-removal-event-30';
$i=['id'=>20,'round_id'=>1,'invitation_id'=>20,'alliance_id'=>10,'issuer_id'=>1,'recipient_id'=>2,'actor_id'=>1,'revision'=>0,'round_revision'=>2,'alliance_revision'=>2,'actor_revision'=>0,'peer_revision'=>0,'occurred_epoch'=>102,'request_id'=>'history-invite-20','action'=>'issue','join_event_id'=>null];
$inv=[$i,array_replace($i,['id'=>21,'actor_id'=>2,'revision'=>1,'action'=>'accept','join_event_id'=>13,'occurred_epoch'=>103,'request_id'=>'history-invite-21'])];
$admin=[['id'=>30,'round_id'=>1,'alliance_id'=>10,'actor_id'=>1,'target_id'=>2,'round_revision'=>2,'alliance_revision'=>3,'actor_revision'=>0,'target_revision'=>0,'joined_event_id'=>13,'removal_event_id'=>14,'occurred_epoch'=>104,'action'=>'remove_member','request_id'=>'history-admin-30']];
$v=['id'=>40,'round_id'=>1,'alliance_id'=>10,'actor_id'=>2,'actor_joined_event_id'=>11,'target_id'=>null,'relationship_id'=>null,'relationship_revision'=>null,'stream_revision'=>0,'round_revision'=>2,'alliance_revision'=>1,'actor_revision'=>0,'occurred_epoch'=>101,'request_id'=>'history-message-40','action'=>'message_send','body'=>'private'];
$state=P::reconcile(1,100,200,$events,$inv,$admin,[$v]);
hcheck(count($state['intervals'])===3 && $state['active_memberships']===[1=>10]);
hcheck($state['intervals'][11]['departure_kind']==='fixture_leave' && $state['intervals'][13]['administration_id']===30 && $state['intervals'][13]['invitation_id']===20);
$page=P::personalPage($state['intervals'],2,0,1);hcheck($page['next_after']===11 && count($page['items'])===1);
hcheck(P::personalPage($state['intervals'],2,11,1)['items'][0]['interval_id']===13);
hcheck(P::personalPage($state['intervals'],3,0,25)['items']===[]);
hcheck(!isset($page['items'][0]['body']) && !isset($page['items'][0]['members']));
hcheck(hdenied(fn()=>P::reconcile(1,100,200,$events,[],$admin,[$v])));
hcheck(hdenied(fn()=>P::reconcile(1,100,200,$events,$inv,[],[$v])));
hcheck(hdenied(fn()=>P::reconcile(1,100,200,$events,$inv,$admin,[$v,$v])));
hcheck(hdenied(fn()=>P::reconcile(1,100,200,$events,$inv,$admin,[array_replace($v,['alliance_revision'=>2])])));
hcheck(hdenied(fn()=>P::reconcile(2,100,200,$events,$inv,$admin,[$v])));
foreach (['ACTIVE','CLOSING','FINALIZED','ARCHIVED'] as $r) foreach ([99,100,199,200,201] as $now) {
 hcheck(P::lifecycle($r,$now,100,200)===($r==='ARCHIVED'?'archived':($r==='ACTIVE' && $now>=100 && $now<200?'active':'closed')));
}
hcheck(hdenied(fn()=>P::lifecycle('UNKNOWN',100,100,200)));
foreach ([-1,0,1,25,26,PHP_INT_MAX] as $limit) { hcheck((P::personalPage($state['intervals'],2,0,$limit)!==null)===($limit>=1 && $limit<=25)); }
for ($i=0;$i<100;$i++) { hcheck(P::reconcile(1,100,200,$events,$inv,$admin,[$v])===$state); }
echo "PASS: $n lifecycle assertions\n";
