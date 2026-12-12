<?php
declare(strict_types=1);
require __DIR__.'/offline-lifecycle-check.php';
use App\Domain\Alliance\LifecyclePolicy as L;
use App\Domain\Alliance\InvitationPolicy as I;
use App\Domain\Alliance\VisibilityPolicy as V;
$base=[$events,$inv,$admin,[$v]];$n=0;$digests=[];
function runHistory(int $seed,array $base): array {
 [$e,$i,$a,$v]=$base;$round=$seed;$offset=$seed*1000;
 // Vary participant identities, round scope and timestamps independently of global event IDs.
 $people=[1=>1+$offset,2=>2+$offset,3=>3+$offset,4=>4+$offset];
 foreach ([$e,$i,$a,$v] as $unused) { /* independent ledgers below */ }
 foreach ($e as &$x) {$x['round_id']=$round;$x['empire_id']=$people[$x['empire_id']];$x['occurred_epoch']+=$offset;}unset($x);
 foreach ($i as &$x) {$x['round_id']=$round;foreach (['issuer_id','recipient_id','actor_id'] as $k) {$x[$k]=$people[$x[$k]];}$x['occurred_epoch']+=$offset;}unset($x);
 foreach ($a as &$x) {$x['round_id']=$round;$x['actor_id']=$people[1];$x['target_id']=$people[2];$x['occurred_epoch']+=$offset;}unset($x);
 foreach ($v as &$x) {$x['round_id']=$round;$x['actor_id']=$people[2];$x['occurred_epoch']+=$offset;}unset($x);
 foreach (['reject','cancel'] as $j=>$action) {
  $id=22+2*$j;$root=array_replace($i[0],['id'=>$id,'invitation_id'=>$id,'recipient_id'=>$people[3+$j],'alliance_revision'=>4,'occurred_epoch'=>105+$offset,'request_id'=>'integration-invite-'.$id]);
  $i[]=$root;$i[]=array_replace($root,['id'=>$id+1,'actor_id'=>$action==='cancel'?$people[1]:$people[3+$j],'revision'=>1,'action'=>$action,'request_id'=>'integration-invite-'.($id+1)]);
 }
 $root=array_replace($v[0],['id'=>41,'actor_id'=>$people[1],'actor_joined_event_id'=>10,'target_id'=>$people[3+($seed%2)],'relationship_id'=>41,'relationship_revision'=>0,'stream_revision'=>1,'alliance_revision'=>4,'occurred_epoch'=>105+$offset,'request_id'=>'integration-enemy-41','action'=>'enemy_add','body'=>null]);
 $v[]=$root;$v[]=array_replace($root,['id'=>42,'relationship_revision'=>1,'stream_revision'=>2,'action'=>'enemy_remove','request_id'=>'integration-enemy-42']);
 $v[]=array_replace($root,['id'=>43,'relationship_id'=>43,'stream_revision'=>3,'request_id'=>'integration-enemy-43']);
 $state=L::reconcile($round,100+$offset,200+$offset,$e,$i,$a,$v);
 hcheck($state['active_memberships']===[$people[1]=>10]);
 hcheck(count($state['intervals'])===3 && $state['pending']===[] && array_values($state['enemies'])===[43]);
 hcheck(L::personalPage($state['intervals'],$people[2],0,25)['items'][1]['administration_id']===30);
 hcheck(L::personalPage($state['intervals'],$people[3],0,25)['items']===[]);
 hcheck(I::view($round,$people[3],array_slice($i,0,2),100+$offset,200+$offset)===null);
 hcheck(!V::visibleSince(1,3,'member') && !V::visibleSince(4,3,null));
 hcheck(L::lifecycle('ACTIVE',200+$offset,100+$offset,200+$offset)==='closed');
 hcheck(hdenied(fn()=>L::reconcile($round,100+$offset,200+$offset,$e,$i,$a,array_merge($v,[$v[3]]))));
 hcheck(hdenied(fn()=>L::reconcile($round+1,100+$offset,200+$offset,$e,$i,$a,$v)));
 return $state;
}
$start=hrtime(true);
for ($seed=1;$seed<=100;$seed++) {
 $first=runHistory($seed,$base);$second=runHistory($seed,$base);hcheck($first===$second);
 $digests[]=hash('sha256',json_encode($first,JSON_THROW_ON_ERROR));
}
echo 'PASS: '.$n.' integration assertions; 100 seeds, 200 replays; digest '.hash('sha256',implode('',$digests)).PHP_EOL;
echo 'Elapsed ms: '.round((hrtime(true)-$start)/1e6,2).PHP_EOL;
