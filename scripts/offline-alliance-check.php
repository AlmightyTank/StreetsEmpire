<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Alliance/AlliancePolicy.php';
use App\Domain\Alliance\AlliancePolicy as A;
$n=0;
function acheck(bool $ok): void { global $n; ++$n; if (!$ok) { throw new RuntimeException('Assertion '.$n); } }
function denied(callable $f): bool { try { $f(); return false; } catch (DomainException) { return true; } }
function event(int $revision,int $empire,string $kind,int $alliance=100,?int $seq=null): array {
    $seq??=$revision;
    return ['id'=>100+$seq,'round_id'=>1,'alliance_id'=>$alliance,'revision'=>$revision,'round_sequence'=>$seq,'round_revision'=>2,
        'empire_id'=>$empire,'empire_revision'=>0,'occurred_epoch'=>100+$seq,'kind'=>$kind,'request_id'=>sprintf('alliance-fixture-%04d',$seq)];
}
function replay(array $events): array { return A::replay(1,100,$events,100,1000); }
function allRound(array $events): array { return A::reconcileRound(1,$events,100,1000); }
$events=[event(0,1,'fixture_create')];
for ($i=2;$i<=20;$i++) { $events[]=event($i-1,$i,'fixture_join'); $s=replay($events); acheck(count($s['members'])===$i && $s['revision']===$i-1 && !$s['gameplay_allowed']); }
acheck(denied(fn()=>replay([...$events,event(20,21,'fixture_join')])));
acheck(denied(fn()=>replay([...$events,event(20,1,'fixture_leave')])));
$events[]=event(20,2,'fixture_leave');$events[]=event(21,21,'fixture_join');$s=replay($events);
acheck(count($s['members'])===20 && !in_array(2,$s['members'],true));
acheck(A::memberView(1,100,2,$events,100,1000)===null && A::memberView(1,100,1,$events,100,1000)===$s && A::memberView(1,100,99,$events,100,1000)===null);
acheck(array_keys($s)===['round_id','alliance_id','founder_empire_id','revision','members','gameplay_allowed']);
acheck(replay(array_slice($events,0,20))['members']===range(1,20));
foreach (['id'=>100,'round_id'=>2,'alliance_id'=>101,'revision'=>99,'round_sequence'=>0,'round_revision'=>1,'empire_id'=>0,'empire_revision'=>-1,'occurred_epoch'=>99,'kind'=>'join','request_id'=>'bad'] as $k=>$v) { $bad=$events;$bad[1][$k]=$v;acheck(denied(fn()=>replay($bad))); }
foreach (array_keys($events[0]) as $k) { $bad=$events;unset($bad[0][$k]);acheck(denied(fn()=>replay($bad))); }
foreach (array_keys($events[0]) as $k) { foreach ([null,[],true] as $v) { $bad=$events;$bad[0][$k]=$v;acheck(denied(fn()=>replay($bad))); } }
foreach ([-1,0,1,19,20,21,PHP_INT_MAX] as $id) { $e=event(1,$id,'fixture_join'); $ok=$id>1; acheck(denied(fn()=>replay([$events[0],$e]))!==$ok); }
acheck(denied(fn()=>replay([])));acheck(denied(fn()=>replay([$events[0],event(2,3,'fixture_join')])));
acheck(denied(fn()=>A::replay(2,100,$events,100,1000)));acheck(denied(fn()=>A::replay(1,100,$events,100,101)));
acheck(denied(fn()=>A::replay(1,100,$events,100,PHP_INT_MAX)));
acheck(A::nextRevision('fixture_create',null,null)===0);acheck(A::nextRevision('fixture_create',100,null)===null);
foreach (['fixture_join','fixture_leave'] as $kind) { foreach ([-1,0,1,PHP_INT_MAX-1,PHP_INT_MAX] as $r) { acheck(A::nextRevision($kind,100,$r)===($r<0||$r===PHP_INT_MAX?null:$r+1)); } }
acheck(A::nextRevision('historical_join',100,0)===null);acheck(A::nextRevision('fixture_join',null,0)===null);
foreach ([15,16,64,65] as $len) { acheck(A::validRequest(str_repeat('a',$len))===($len>=16&&$len<=64)); }
acheck(!A::validRequest(str_repeat('a',16)."\n"));
$two=[event(0,1,'fixture_create'),event(0,3,'fixture_create',101,1),event(1,2,'fixture_join',100,2),event(2,2,'fixture_leave',100,3),event(1,2,'fixture_join',101,4)];
$both=allRound($two);acheck($both['active_memberships']===[1=>100,2=>101,3=>101]);acheck($both['alliances'][100]['members']===[1]);acheck($both['alliances'][101]['members']===[2,3]);
acheck(allRound([])['active_memberships']===[]);
$bad=$two;$bad[3]['empire_id']=4;acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['empire_id']=1;acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['id']=$bad[2]['id'];acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['request_id']=$bad[2]['request_id'];acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['round_sequence']=5;acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[2]['empire_revision']=1;acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['round_revision']=1;acheck(denied(fn()=>allRound($bad)));
$bad=$two;$bad[4]['occurred_epoch']=102;acheck(denied(fn()=>allRound($bad)));
for ($seed=0;$seed<100;$seed++) {
    $round=[event(0,1,'fixture_create'),event(0,2,'fixture_create',101,1)];$seq=2;$revisions=[100=>0,101=>0];
    for ($i=3;$i<=20;$i++) { $a=100+($i+$seed)%2;$round[]=event(++$revisions[$a],$i,'fixture_join',$a,$seq++); }
    for ($i=3;$i<=20;$i++) { $a=100+($i+$seed)%2;$b=201-$a;$round[]=event(++$revisions[$a],$i,'fixture_leave',$a,$seq++);$round[]=event(++$revisions[$b],$i,'fixture_join',$b,$seq++); }
    $state=allRound($round);acheck(count($state['active_memberships'])===20 && !$state['gameplay_allowed']);
    for ($i=3;$i<=20;$i++) { acheck($state['active_memberships'][$i]===101-($i+$seed)%2); }
    acheck(allRound($round)===$state);acheck(replay($events)===$s);
}
// Exercise the actual migration checksum wrapper with a capture-only DB facade.
// This does not parse or execute PostgreSQL DDL.
class AllianceMigrationStub {}
class AllianceMigrationDbStub { public static array $sql=[]; public static function unprepared(string $sql): void { self::$sql[]=$sql; } }
class_alias(AllianceMigrationStub::class,'Illuminate\\Database\\Migrations\\Migration');
class_alias(AllianceMigrationDbStub::class,'Illuminate\\Support\\Facades\\DB');
$migration=require __DIR__.'/../database/migrations/2026_12_12_000016_create_synthetic_alliances.php';
$migration->up();$migration->down();
$migrationSql=static fn(string $file): string => str_replace("\r\n","\n",(string) file_get_contents(__DIR__.'/../database/sql/'.$file));
acheck(AllianceMigrationDbStub::$sql===[$migrationSql('000016_alliance_up.sql'),$migrationSql('000016_alliance_down.sql')]);
$method=new ReflectionMethod($migration,'applySql');
try { $method->invoke($migration,'000016_alliance_up.sql',str_repeat('0',64)); acheck(false); }
catch (LogicException $e) { acheck($e->getMessage()==='Alliance migration checksum mismatch.'); }
acheck(count(AllianceMigrationDbStub::$sql)===2);
echo "PASS: $n alliance assertions\n";
