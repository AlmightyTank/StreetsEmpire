<?php
declare(strict_types=1);
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
require __DIR__.'/../app/Domain/Rules/RulesetRevision.php';
require __DIR__.'/../app/Domain/Rounds/RoundPolicy.php';
use App\Domain\Rules\CanonicalJson as C;
use App\Domain\Rules\RulesetRevision as R;
use App\Domain\Rounds\RoundPolicy as P;
$count=0;
function check(bool $ok,string $name): void { global $count; if (!$ok) { throw new RuntimeException('FAIL: '.$name); } ++$count; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (InvalidArgumentException|JsonException $e) { return true; } }
$a=json_decode('{"z":null,"a":{"b":2,"a":1},"list":[3,1],"empty":{}}');
$b=json_decode('{"empty":{},"list":[3,1],"a":{"a":1,"b":2},"z":null}');
check(C::encode($a)==='{"a":{"a":1,"b":2},"empty":{},"list":[3,1],"z":null}','canonical golden');
check(C::hash($a)===C::hash($b),'object order');
check(C::hash($a)!==C::hash((object)['z'=>null,'a'=>$a->a,'list'=>[1,3],'empty'=>(object)[]]),'array order');
check(C::hash((object)[])!==C::hash([]),'empty object vs array');
check(C::hash(1)!==C::hash('1'),'type boundary');
check(C::encode(C::decode(C::encode($a)))===C::encode($a),'round trip');
foreach (['{"a":1,"a":2}','{"b":1,"a":2}','{"a":1.0}','{"a":9223372036854775808}',"{\"a\":1}\n"] as $bad) { check(rejects(fn()=>C::decode($bad)),'reject ambiguous or noncanonical'); }
check(rejects(fn()=>C::encode(['a'=>1])),'reject associative PHP array');
check(rejects(fn()=>C::encode(1.25)),'reject float');
check(rejects(fn()=>R::pinned('tampered',R::RC1_BLOB)),'reject wrong reference bytes');
check(R::synthetic()->live_activation===false && R::synthetic()->targetEdition==='synthetic-only','synthetic isolation');
check(P::validSchedule(10,20,30,40,1),'valid schedule');
check(P::validSchedule(10,20,20,40,1),'adjacent windows');
foreach ([[10,10,30,40,1],[10,31,30,40,1],[10,20,30,30,1],[-1,20,30,40,1],[10,20,30,40,0],[10,20,30,P::MAX_EPOCH+1,1]] as $v) { check(!P::validSchedule(...$v),'invalid schedule'); }
check(!P::canReserve('SCHEDULED',10,10,20,0,1),'state gate');
check(!P::canReserve('REGISTRATION',9,10,20,0,1),'before open');
check(P::canReserve('REGISTRATION',10,10,20,0,1),'open boundary');
check(P::canReserve('REGISTRATION',19,10,20,0,1),'last second');
check(!P::canReserve('REGISTRATION',20,10,20,0,1),'close boundary');
check(!P::canReserve('REGISTRATION',11,10,20,1,1),'capacity');
check(!P::canReserve('REGISTRATION',11,10,20,-1,1),'negative count');
foreach ([['SCHEDULED',9,false,null],['SCHEDULED',10,false,'REGISTRATION'],['REGISTRATION',29,false,null],['REGISTRATION',30,false,'ACTIVE'],['REGISTRATION',40,false,null],['ACTIVE',39,false,null],['ACTIVE',40,false,'CLOSING'],['CLOSING',40,false,null],['CLOSING',40,true,'FINALIZED'],['FINALIZED',40,true,'ARCHIVED'],['ARCHIVED',40,true,null]] as [$state,$now,$ready,$expected]) { check(P::next($state,$now,10,30,40,$ready)===$expected,'lifecycle transition'); }
check(!P::actionWindow('REGISTRATION',30,30,40),'action state');
check(!P::actionWindow('ACTIVE',29,30,40),'action before start');
check(P::actionWindow('ACTIVE',30,30,40),'action start');
check(!P::actionWindow('ACTIVE',40,30,40),'action close');
// The normal validation gate requires all pinned evidence. Pure-only is an explicit partial test.
if (($argv[1] ?? '') !== '--pure-only') {
    [$m,$approval]=R::reference(dirname(__DIR__));
    check($m->revision===R::RC1 && count($approval->decisions)===5,'pinned reference and approval');
    check(C::decode(C::encode($m))->live_activation===false,'reference canonical denial');
}
echo "PASS: $count ruleset/lifecycle assertions\n";
