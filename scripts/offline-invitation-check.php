<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Alliance/AlliancePolicy.php';
require __DIR__.'/../app/Domain/Alliance/InvitationPolicy.php';
use App\Domain\Alliance\InvitationPolicy as P;
$n=0;
function icheck(bool $ok): void { global $n; ++$n; if (!$ok) { throw new RuntimeException('Assertion '.$n); } }
function reject(callable $f): bool { try {$f();return false;}catch(DomainException){return true;} }
$root=['id'=>1,'round_id'=>1,'invitation_id'=>1,'alliance_id'=>9,'issuer_id'=>2,'recipient_id'=>3,'actor_id'=>2,'revision'=>0,'round_revision'=>2,'alliance_revision'=>0,'actor_revision'=>0,'peer_revision'=>0,'occurred_epoch'=>100,'request_id'=>'invitation-000001','action'=>'issue','join_event_id'=>null];
foreach (['accept','reject','cancel'] as $action) {
 $end=array_replace($root,['id'=>2,'actor_id'=>$action==='cancel'?2:3,'revision'=>1,'occurred_epoch'=>101,'request_id'=>'invitation-000002','action'=>$action,'join_event_id'=>$action==='accept'?5:null]);
 $events=[$root,$end];$s=P::replay(1,$events,100,200);
 icheck($s['status']===$action && $s['revision']===1 && !$s['gameplay_allowed']);
 icheck(P::view(1,2,$events,100,200)===$s && P::view(1,3,$events,100,200)===$s && P::view(1,4,$events,100,200)===null);
 icheck(reject(fn()=>P::replay(1,[$root,$end,$end],100,200)));
 foreach (['round_id'=>2,'id'=>1,'invitation_id'=>7,'alliance_id'=>10,'issuer_id'=>9,'recipient_id'=>8,'actor_id'=>4,'revision'=>2,'round_revision'=>1,'alliance_revision'=>-1,'actor_revision'=>-1,'peer_revision'=>-1,'occurred_epoch'=>99,'request_id'=>$root['request_id'],'action'=>'issue','join_event_id'=>$action==='accept'?null:5] as $k=>$v) { $bad=$end;$bad[$k]=$v;icheck(reject(fn()=>P::replay(1,[$root,$bad],100,200))); }
 foreach (array_keys($end) as $k) { $bad=$end;unset($bad[$k]);icheck(reject(fn()=>P::replay(1,[$root,$bad],100,200))); }
}
foreach (['issue','accept','reject','cancel','bad'] as $action) foreach ([1,2,3,4] as $actor) foreach ([null,'issue','accept','reject','cancel'] as $status) foreach ([0,1,19,20,21,PHP_INT_MAX] as $count) foreach ([false,true] as $member) {
 $expect=$count>=1 && $count<=20 && match($action){'issue'=>$actor===2 && $status===null && !$member && $count<20,'accept'=>$actor===3 && $status==='issue' && !$member && $count<20,'reject'=>$actor===3 && $status==='issue','cancel'=>$actor===2 && $status==='issue',default=>false};
 icheck(P::allowed($action,$actor,2,3,$status,$count,$member)===$expect);
}
foreach (array_keys($root) as $k) { $bad=$root;unset($bad[$k]);icheck(reject(fn()=>P::replay(1,[$bad],100,200))); }
icheck(reject(fn()=>P::replay(1,[$root],100,100)));icheck(reject(fn()=>P::replay(2,[$root],100,200)));
echo "PASS: $n invitation assertions\n";
