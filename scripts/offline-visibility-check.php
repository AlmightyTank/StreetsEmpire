<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Alliance/AlliancePolicy.php';
require __DIR__.'/../app/Domain/Alliance/VisibilityPolicy.php';
use App\Domain\Alliance\VisibilityPolicy as P;
$n=0;
function vcheck(bool $ok): void { global $n; ++$n; if (!$ok) { throw new RuntimeException('Assertion '.$n); } }
function vdenied(callable $f): bool { try {$f();return false;}catch(DomainException){return true;} }
foreach ([null,'founder','member','officer',''] as $role) foreach (['enemy_add','enemy_remove','roster','enemy_list','enemy_history','message_send','messages','notifications','combat','public','diplomacy',''] as $action) {
 $expect=match($action){'enemy_add','enemy_remove'=>$role==='founder','roster','enemy_list','enemy_history','message_send','messages','notifications'=>in_array($role,['founder','member'],true),default=>false};
 vcheck(P::allows($action,$role)===$expect);
}
foreach ([null,'founder','member'] as $role) foreach ([-1,0,1,2,PHP_INT_MAX] as $actor) foreach ([-1,0,1,2,PHP_INT_MAX] as $target) foreach ([false,true] as $member) foreach ([null,0,1,2] as $active) foreach ([null,0,1,2] as $expected) foreach (['enemy_add','enemy_remove','combat'] as $action) {
 $ok=$role==='founder' && min($actor,$target)>0 && $actor!==$target && match($action){'enemy_add'=>!$member && $active===null && $expected===null,'enemy_remove'=>$active!==null && $active>0 && $expected===$active,default=>false};
 vcheck(P::relationship($action,$role,$actor,$target,$member,$active,$expected)===$ok);
}
foreach ([null,'founder','member','officer'] as $role) foreach ([-1,0,1,2,PHP_INT_MAX] as $event) foreach ([-1,0,1,2,PHP_INT_MAX] as $joined) { vcheck(P::visibleSince($event,$joined,$role)===(in_array($role,['founder','member'],true) && $joined>=0 && $event>=$joined)); }
foreach ([-1,0,1,PHP_INT_MAX] as $after) foreach ([0,1,25,26,PHP_INT_MAX] as $limit) { vcheck(P::page($after,$limit)===($after>=0 && $limit>=1 && $limit<=25)); }
foreach (['',' ','text',str_repeat('a',500),str_repeat('a',501),"x\n","x\0",'é','<script>'] as $i=>$body) { vcheck(P::message($body)===in_array($i,[2,3,8],true)); }
$a=['id'=>8,'round_id'=>1,'alliance_id'=>10,'actor_id'=>1,'target_id'=>2,'relationship_id'=>8,'relationship_revision'=>0,'stream_revision'=>0,'round_revision'=>2,'alliance_revision'=>0,'actor_revision'=>0,'occurred_epoch'=>100,'action'=>'enemy_add','request_id'=>'relationship-001'];
$b=array_replace($a,['id'=>9,'relationship_revision'=>1,'stream_revision'=>2,'occurred_epoch'=>101,'action'=>'enemy_remove','request_id'=>'relationship-002']);
vcheck(P::replay(1,10,[$a],100,200)['active']);vcheck(!P::replay(1,10,[$a,$b],100,200)['active']);
foreach (array_keys($a) as $k) { $bad=$a;unset($bad[$k]);vcheck(vdenied(fn()=>P::replay(1,10,[$bad],100,200))); }
foreach (['round_id'=>2,'alliance_id'=>11,'id'=>8,'actor_id'=>3,'target_id'=>4,'relationship_id'=>9,'relationship_revision'=>2,'stream_revision'=>0,'round_revision'=>1,'alliance_revision'=>-1,'actor_revision'=>-1,'occurred_epoch'=>99,'action'=>'enemy_add','request_id'=>$a['request_id']] as $k=>$v) { $bad=$b;$bad[$k]=$v;vcheck(vdenied(fn()=>P::replay(1,10,[$a,$bad],100,200))); }
vcheck(vdenied(fn()=>P::replay(1,10,[$a,$b,$b],100,200)));vcheck(vdenied(fn()=>P::replay(2,10,[$a],100,200)));vcheck(vdenied(fn()=>P::replay(1,10,[$a],100,100)));
echo "PASS: $n visibility assertions\n";
