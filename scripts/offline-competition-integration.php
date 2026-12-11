<?php
declare(strict_types=1);
// Reuse the funded actor fixture and its participation regressions without counting them twice.
ob_start();require __DIR__.'/offline-participation-check.php';ob_end_clean();
require __DIR__.'/../app/Domain/Competition/EncounterHistoryPolicy.php';
require __DIR__.'/../app/Domain/Competition/OpponentPolicy.php';
require __DIR__.'/../app/Domain/Empire/PartialValuation.php';
use App\Domain\Competition\EncounterHistoryPolicy as H;
use App\Domain\Competition\EncounterPolicy as E;
use App\Domain\Competition\EncounterFixture as EF;
use App\Domain\Competition\OpponentPolicy as O;
use App\Domain\Competition\ParticipationPolicy as P;
use App\Domain\Competition\SkirmishPolicy as S;
use App\Domain\Competition\SkirmishFixture as SF;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Empire\PartialValuation as V;
use App\Domain\Store\PurchasePolicy as B;
use App\Domain\Store\SalePolicy as Sell;
$n=0;
// Four independent copies of the legitimate funded prefix, with globally distinct event identities.
$base=$args;array_pop($base[4]);unset($base[5][$id]);$base[22]=[];--$base[2]['revision'];$base[2]['turns']=2;
function funded(array $base,int $empire): array {
    $offset=$empire*10000;
    foreach ($base[4] as &$ev) { $ev['id']+=$offset; } unset($ev);
    foreach ([5,6,8,10,12,14,16,18,20,22] as $index) {
        $map=[];foreach ($base[$index] as $key=>$row) { if ($index===14) { $row['action_event_id']+=$offset; } $map[$key+$offset]=$row; }$base[$index]=$map;
    }
    L::verify(...$base);return $base;
}
function addEvent(array &$a,int $empire,string $kind,int $now,int $after,int $intervals=0,int $discard=0): int {
    $rev=count($a[4]);$id=$empire*10000+$rev+1;
    $a[4][]=['id'=>$id,'revision'=>$rev,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$a[2]['turn_boundary'],'boundary_after'=>$after,'intervals'=>$intervals,'discarded_turns'=>$discard];
    $a[2]['revision']=$rev;$a[2]['turn_boundary']=$after;return $id;
}
function accrue(array &$a,int $empire,int $now): void {
    $old=$a[2]['turns'];$t=T::reconcile($old,$a[2]['turn_boundary'],$now);
    if ($t['intervals']===0) { return; }
    $id=addEvent($a,$empire,'ordinary_turns',$now,$t['boundary'],$t['intervals'],$t['discarded']);
    $a[5][$id]=['RES-002'=>[$old,$t['balance'],$t['granted']]];$a[2]['turns']=$t['balance'];
}
function trade(array &$a,int $empire,int $now,bool $buy,int $qty): void {
    $s=$a[2];$stock=$a[3];$asset='RES-010';$hash=B::catalogHash();
    $q=$buy?B::settle($s['cash_cents'],$stock,35,$s['crew_morale'],$s['enforcer_morale'],$hash,'STORE-002',$asset,$qty):Sell::settle($s['cash_cents'],$stock,35,$s['crew_morale'],$s['enforcer_morale'],$hash,'STORE-002',$asset,$qty);
    $id=addEvent($a,$empire,$buy?'purchase':'sale',$now,$s['turn_boundary']);
    $q+=['request_id'=>'competition-trade-'.$id,'requested_revision'=>$s['revision'],'result_revision'=>$a[2]['revision'],'occurred_epoch'=>$now];
    $a[$buy?18:20][$id]=$q;$a[5][$id]=['RES-001'=>[$s['cash_cents'],$q['cash_after'],$q['cash_after']-$s['cash_cents']],$asset=>[$stock[$asset],$q['stock_after'],$q['stock_after']-$stock[$asset]]];
    $a[2]['cash_cents']=$q['cash_after'];$a[2]['crew_morale']=$q['crew_morale_after'];$a[2]['enforcer_morale']=$q['enforcer_morale_after'];$a[3][$asset]=$q['stock_after'];
}
function historyPrefix(array $a): array {
    $events=[];$deltas=[];foreach ($a[4] as $ev) {
        $events[]=['id'=>$ev['id'],'revision'=>$ev['revision'],'kind'=>$ev['kind']];
        $d=array_intersect_key($a[5][$ev['id']]??[],$a[3]);if ($d!==[]) { $deltas[$ev['id']]=$d; }
    }return ['events'=>$events,'deltas'=>$deltas];
}
function participant(array $a,int $empire): array { return ['round'=>1,'id'=>$empire,'account'=>$empire+100,'active'=>true,'revision'=>$a[2]['revision'],'turns'=>$a[2]['turns']]; }
function record(int $id,int $actor,int $target,array $a,array $b,int $now,string $category): array {
    return ['id'=>$id,'round_id'=>1,'actor_empire_id'=>$actor,'target_empire_id'=>$target,'actor_revision'=>$a[2]['revision'],'target_revision'=>$b[2]['revision'],'occurred_epoch'=>$now,'turn_cost_reference'=>2,'turns_charged'=>0,'category'=>$category,'competition_hash'=>EF::hash(),'economy_hash'=>EF::manifest()->economyHash,'record_status'=>'UNSETTLED','request_id'=>'competition-encounter-'.$id];
}
function settlement(array &$a,array $b,array $enc,int $now): array {
    $before=$a[2];$q=S::settle($before['turns'],$a[3]['RES-009'],$before['revision'],$b[2]['revision'],$enc,$now,SF::hash());
    $event=addEvent($a,$enc['actor_empire_id'],'skirmish_test',$now,$before['turn_boundary']);
    $q+=['round_id'=>1,'empire_id'=>$enc['actor_empire_id'],'event_id'=>$event,'encounter'=>$enc,'participation_version'=>1,'participation'=>P::snapshot($enc,$a[3],$b[3]),'target_history'=>historyPrefix($b)];
    $a[22][$event]=$q;$a[5][$event]=['RES-002'=>[$before['turns'],$q['turn_after'],-2]];$a[2]['turns']=$q['turn_after'];return $q;
}
function runHistory(array $base,int $seed): array {
    $players=[];foreach (range(1,4) as $i) { $players[$i]=funded($base,$i); }
    $records=[];$outcomes=[];$serial=0;$now=120600;$charges=0;
    for ($cycle=0;$cycle<4;$cycle++) {
        $now+=600;$order=range(1,4);usort($order,fn($a,$b)=>strcmp(hash('sha256',"$seed:$cycle:$a"),hash('sha256',"$seed:$cycle:$b")) ?: $a<=>$b);
        foreach ($order as $i) { accrue($players[$i],$i,$now);trade($players[$i],$i,$now,true,1+($seed+$i+$cycle)%3); }
        foreach ($order as $j=>$actor) {
            $target=$order[($j+1)%4];$a=&$players[$actor];$b=$players[$target];
            $candidates=[];foreach ($players as $i=>$p) { if ($i!==$actor) { $candidates[]=['id'=>$i,'revision'=>$p[2]['revision'],'cash_cents'=>$p[2]['cash_cents']]; } }
            check(count(O::page($candidates,0,3)['items'])===3 && array_keys(O::page($candidates,0,3)['items'][0])===['empire_id','revision']);
            $e=record(++$serial,$actor,$target,$a,$b,$now,'PVP-001');$records[$serial]=$e;
            $stale=record(++$serial,$actor,$target,$a,$b,$now,'PVP-002');$records[$serial]=$stale;
            $pre=[1,'ACTIVE',0,200000,$now,$now,participant($a,$actor),participant($b,$target),'PVP-001',$e['request_id'],$e['actor_revision'],$e['target_revision'],$a[3]['RES-009']];
            check(O::preflight(...$pre));$bad=$pre;--$bad[10];check(!O::preflight(...$bad));$bad=$pre;$bad[4]=200000;check(!O::preflight(...$bad));
            $original=$a;$targetBefore=$b;$receipt=settlement($a,$b,$e,$now);$outcomes[$e['id']]=$receipt;$charges+=2;
            L::verify(...$a);L::verify(...$b);
            check($a[2]['turns']===$original[2]['turns']-2 && $a[3]===$original[3] && $a[2]['cash_cents']===$original[2]['cash_cents'] && $players[$target]===$targetBefore);
            check(V::project($a[2]['cash_cents'],$a[3])===V::project($original[2]['cash_cents'],$original[3]));
            check(rejects(fn()=>S::settle($a[2]['turns'],1,$a[2]['revision'],$b[2]['revision'],$e,$now,SF::hash())));
            $bad=$a;$bad[22][$receipt['event_id']]['participation']['actor']['vehicles']=999;check(rejects(fn()=>L::verify(...$bad)));
            $bad=$a;unset($bad[22][$receipt['event_id']]);check(rejects(fn()=>L::verify(...$bad)));
            // An otherwise valid second settlement with a reused identity must fail ledger replay.
            $bad=$a;accrue($bad,$actor,$now+600);$dup=record($e['id'],$actor,$target,$bad,$b,$now+600,'PVP-001');settlement($bad,$b,$dup,$now+600);check(rejects(fn()=>L::verify(...$bad)));
            $incoming=H::project(1,$target,$e,$receipt,$a[2]['revision'],$b[2]['revision'],0,200000,$now,'ACTIVE');
            check(H::counterReference($incoming,$b[2]['revision'],$a[2]['revision'],$b[2]['revision'],$a[2]['revision'],true)['counterattack_allowed']===false);
            check(H::counterReference($incoming,$b[2]['revision'],$a[2]['revision'],$b[2]['revision']+1,$a[2]['revision'],true)===null);
            check(rejects(fn()=>H::project(1,99,$e,$receipt,$a[2]['revision'],$b[2]['revision'],0,200000,$now,'ACTIVE')));
            check(H::project(1,$actor,$stale,null,$a[2]['revision'],$b[2]['revision'],0,200000,$now,'ACTIVE')['status']==='STALE');unset($a);
        }
        foreach ($players as $i=>&$p) { trade($p,$i,$now,false,1);L::verify(...$p); }unset($p);
    }
    $statuses=['TEST_SETTLED'=>0,'EXPIRED'=>0];$views=0;
    foreach ($players as $i=>$a) {
        L::verify(...$a);$items=[];
        foreach ($records as $id=>$e) { if (!in_array($i,[$e['actor_empire_id'],$e['target_empire_id']],true)) { continue; }
            $item=H::project(1,$i,$e,$outcomes[$id]??null,$players[$e['actor_empire_id']][2]['revision'],$players[$e['target_empire_id']][2]['revision'],0,200000,200000,'CLOSING');
            ++$statuses[$item['status']];++$views;$items[]=$item;
            check(array_intersect(['request_id','participation_payload','turn_before'],array_keys($item))===[] && !$item['counterattack_allowed']);
            check(H::counterReference($item,$a[2]['revision'],0,$a[2]['revision'],0,false)===null);
        }
        $seen=[];$after=0;do { $window=array_slice(array_values(array_filter($items,fn($x)=>$x['encounter_id']>$after)),0,4);$page=H::page($window,$after,3,'all');$seen=array_merge($seen,$page['items']);$after=$page['next_after']; }while ($after!==null);check($seen===$items);
    }
    $snapshot=array_map(fn($a)=>[$a[2],$a[3]],$players);
    return ['seed'=>$seed,'participants'=>4,'encounters'=>count($records),'settled'=>count($outcomes),'turns_charged'=>$charges,'history_views'=>$views,'closed_statuses'=>$statuses,'ledger_events'=>array_sum(array_map(fn($a)=>count($a[4]),$players)),'digest'=>hash('sha256',json_encode([$players,$records,$outcomes],JSON_THROW_ON_ERROR)),'final'=>$snapshot];
}
$results=[];for ($seed=1;$seed<=8;$seed++) { $first=runHistory($base,$seed);$second=runHistory($base,$seed);check($first===$second);$results[]=$first; }
// Confirmed malformed-history boundary defects: unknown state and malformed counter reference.
$e=$enc;$e['round_id']=1;$e['actor_empire_id']=1;$e['economy_hash']=EF::manifest()->economyHash;$e['record_status']='UNSETTLED';
check(rejects(fn()=>H::project(1,1,$e,null,$e['actor_revision'],$e['target_revision'],0,200000,130000,'UNKNOWN')));
$bad=$e;$bad['category']=[];check(rejects(fn()=>H::project(1,1,$bad,null,$e['actor_revision'],$e['target_revision'],0,200000,130000,'ACTIVE')));
check(H::counterReference(['direction'=>'incoming','status'=>'TEST_SETTLED','outcome_reference'=>['event_id'=>-1]],0,0,0,0,true)===null);
$m=['histories'=>count($results),'deterministic_replays'=>count($results),'assertions'=>$n,'participants'=>array_sum(array_column($results,'participants')),'encounters'=>array_sum(array_column($results,'encounters')),'settled'=>array_sum(array_column($results,'settled')),'turns_charged'=>array_sum(array_column($results,'turns_charged')),'history_views'=>array_sum(array_column($results,'history_views')),'ledger_events'=>array_sum(array_column($results,'ledger_events'))];
echo json_encode(['summary'=>$m,'histories'=>$results],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
