<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','IncomePolicy','ProductionPolicy','ConsumptionPolicy','RetentionPolicy','LedgerAudit'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
use App\Domain\Empire\EmpireFixture as F;
use App\Domain\Empire\OrdinaryTurns as T;
use App\Domain\Empire\ScoutPolicy as S;
use App\Domain\Empire\IncomePolicy as I;
use App\Domain\Empire\ProductionPolicy as P;
use App\Domain\Empire\ConsumptionPolicy as C;
use App\Domain\Empire\RetentionPolicy as R;
use App\Domain\Empire\LedgerAudit as L;
use App\Domain\Empire\RewardPolicy as W;
function need(bool $ok,string $why): void { if (!$ok) { throw new RuntimeException($why); } }
function event(array &$events,string $kind,int $now,int $before,int $after,int $intervals=0,int $discard=0): int {
    $rev=count($events); $id=$rev+1;
    $events[]=['id'=>$id,'revision'=>$rev,'kind'=>$kind,'occurred_epoch'=>$now,'boundary_before'=>$before,'boundary_after'=>$after,'intervals'=>$intervals,'discarded_turns'=>$discard];
    return $id;
}
function simulate(int $seed,string $profile): array {
    $end=56*43200; $stock=F::STOCK; $carry=array_fill_keys(C::RESOURCES,0); $cash=10000; $turns=0; $boundary=0; $cm=100; $em=100; $pay=35;
    $events=[];$deltas=[];$rewards=[];$scouts=[];$incomes=[];$productions=[];$consumptions=[];$departures=[];
    $m=['actions'=>0,'turns'=>0,'gross'=>0,'paid'=>0,'retained'=>0,'produced'=>0,'demand'=>0,'used'=>0,'shortage'=>0,'shortageActions'=>0,'crewDeparted'=>0,'enforcerDeparted'=>0,'crewMoraleSum'=>0,'enforcerMoraleSum'=>0,'checkpoints'=>0,'granted'=>0,'discarded'=>0,'rewardTurns'=>0,'crewRecruited'=>0,'enforcersRecruited'=>0];
    $id=event($events,'initialize',0,0,0);
    foreach (['RES-001'=>$cash,'RES-002'=>$turns]+$stock as $asset=>$v) { $deltas[$id][$asset]=[0,$v,$v]; }
    for ($slot=0;$slot<56;$slot++) {
        if ($profile==='casual-mixed' && $slot%2===1) { continue; }
        $now=$slot*43200+18000;
        $a=T::reconcile($turns,$boundary,$now);
        if ($a['intervals']>0) { $id=event($events,'ordinary_turns',$now,$boundary,$a['boundary'],$a['intervals'],$a['discarded']);$deltas[$id]=['RES-002'=>[$turns,$a['balance'],$a['granted']]];$turns=$a['balance'];$boundary=$a['boundary'];$m['granted']+=$a['granted'];$m['discarded']+=$a['discarded']; }
        if ($slot===0) {
            $g=W::grant($turns,'poll');$id=event($events,'reward_poll',$now,$boundary,$boundary);
            $rewards[$id]=['request_id'=>'poll-request-00001','kind'=>'poll','payload'=>'A','requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now,'eligible_epoch'=>$now,'login_event_id'=>null,'turn_before'=>$turns,'turn_after'=>$g['balance'],'nominal'=>5,'granted'=>$g['granted'],'discarded'=>$g['discarded'],'payout_before'=>$pay,'payout_after'=>$pay];
            $deltas[$id]=['RES-002'=>[$turns,$g['balance'],$g['granted']]];$turns=$g['balance'];$m['rewardTurns']+=$g['granted'];
        }
        $batch=0;
        while ($turns>0) {
            $t=min(30,$turns); $pc=$stock['RES-003'];$pe=$stock['RES-004'];$inc=I::settle($cash,$pc,$t,$pay);
            $scout=match($profile) {'scout-heavy'=>$batch%4!==3,'produce-heavy'=>$batch%4===0,default=>$batch%2===0};
            $id=event($events,$scout?'scout':'produce',$now,$boundary,$boundary);
            $q=['request_id'=>'economic-request-'.$id,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now,'spent_turns'=>$t];
            $money=['pre_crew'=>$pc,'spent_turns'=>$t,'payout_percent'=>$pay,'rate_cents'=>250,'gross_cents'=>$inc['gross'],'crew_share_cents'=>$inc['crew_share'],'retained_cents'=>$inc['retained'],'cash_before'=>$cash,'cash_after'=>$inc['cash']];
            need($inc['gross']===$pc*$t*250 && $inc['gross']===$inc['crew_share']+$inc['retained'],'income conservation');
            $deltas[$id]=['RES-001'=>[$cash,$inc['cash'],$inc['retained']],'RES-002'=>[$turns,$turns-$t,-$t]];
            if ($scout) {
                $district='ACT-00'.(1+($slot+$batch)%5);$rng=hash('sha256',"SE-ECON-02F:$seed:$slot:$batch");$draw=S::recruit($district,$t,$rng);$out=S::settle($turns,$pc,$pe,$t,$draw);
                $scouts[$id]=$q+['district'=>$district,'seed'=>$rng,'crew_recruited'=>$draw['crew'],'enforcers_recruited'=>$draw['enforcers']];$incomes[$id]=$money;
                foreach (['RES-003'=>$out['crew'],'RES-004'=>$out['enforcers']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$v,$v-$stock[$asset]];$stock[$asset]=$v; }
                $m['crewRecruited']+=$draw['crew'];$m['enforcersRecruited']+=$draw['enforcers'];
            } else {
                $out=P::settle($turns,$stock['RES-006'],$pe,$em,$t);$productions[$id]=$q+$money+['pre_enforcers'=>$pe,'pre_morale'=>$em,'rate_hundredths'=>100,'produced'=>$out['produced']];
                need($out['produced']===intdiv($pe*$t*$em,100),'production conservation');
                $deltas[$id]['RES-006']=[$stock['RES-006'],$out['goods'],$out['produced']];$stock['RES-006']=$out['goods'];$m['produced']+=$out['produced'];
            }
            $cash=$inc['cash'];$turns-=$t;$m['turns']+=$t;$m['gross']+=$inc['gross'];$m['paid']+=$inc['crew_share'];$m['retained']+=$inc['retained'];++$m['actions'];
            $action=$id;$c=C::settle($stock,$carry,$pc,$pe,$t,$pay,$cm,$em);$id=event($events,'consume',$now,$boundary,$boundary);$consumptions[$id]=['action_event_id'=>$action,'result_revision'=>$id-1,'payload'=>$c];$short=0;
            foreach ($c['flows'] as $asset=>$f) {
                need($f['used']+$f['shortage']===$f['demand'] && $f['stock_before']-$f['used']===$f['stock_after'] && $f['carry_after']>=0 && $f['carry_after']<100,'flow conservation');
                $deltas[$id][$asset]=[$stock[$asset],$f['stock_after'],-$f['used']];$stock[$asset]=$f['stock_after'];$carry[$asset]=$f['carry_after'];$m['demand']+=$f['demand'];$m['used']+=$f['used'];$m['shortage']+=$f['shortage'];$short+=$f['shortage'];
            }
            $m['shortageActions']+=(int)($short>0);$cm=$c['crew_after'];$em=$c['enforcer_after'];++$batch;
        }
        $activity=$id;$d=R::settle($stock,$pay,$cm,$em);$id=event($events,'depart',$now,$boundary,$boundary);$departures[$id]=['activity_event_id'=>$activity,'checkpoint_slot'=>R::slot(0,$end,$now),'requested_revision'=>$id-2,'result_revision'=>$id-1,'payload'=>$d];
        foreach (['RES-003'=>$d['crew_after'],'RES-004'=>$d['enforcers_after']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$v,$v-$stock[$asset]];$stock[$asset]=$v; }
        $m['crewDeparted']+=$d['crew_departed'];$m['enforcerDeparted']+=$d['enforcers_departed'];$cm=$d['crew_morale_after'];$em=$d['enforcer_morale_after'];$m['crewMoraleSum']+=$cm;$m['enforcerMoraleSum']+=$em;++$m['checkpoints'];
    }
    $state=['revision'=>count($events)-1,'cash_cents'=>$cash,'turns'=>$turns,'turn_boundary'=>$boundary,'payout_percent'=>$pay,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
    $args=[0,$end,$state,$stock,$events,$deltas,$rewards,true,$scouts,true,$incomes,true,$productions,true,$consumptions,true,$departures,true];L::verify(...$args);
    need($cash===10000+$m['retained'] && $m['gross']===$m['paid']+$m['retained'] && $m['demand']===$m['used']+$m['shortage'],'round totals');
    need($turns===$m['granted']+$m['rewardTurns']-$m['turns'] && $stock['RES-003']===1+$m['crewRecruited']-$m['crewDeparted'] && $stock['RES-004']===1+$m['enforcersRecruited']-$m['enforcerDeparted'],'population and turns');
    return ['metrics'=>$m,'cash'=>$cash,'crew'=>$stock['RES-003'],'enforcers'=>$stock['RES-004'],'events'=>count($events),'digest'=>hash('sha256',serialize($args))];
}
function rejects(array $a): bool { try { L::verify(...$a); return false; } catch (DomainException) { return true; } }
$initial=[];foreach (['RES-001'=>10000,'RES-002'=>0]+F::STOCK as $a=>$v) { $initial[$a]=[0,$v,$v]; }
$events=[];event($events,'initialize',0,0,0);event($events,'ordinary_turns',600,0,600,1);
$state=['revision'=>1,'cash_cents'=>10000,'turns'=>2,'turn_boundary'=>600,'payout_percent'=>35,'city_id'=>'CITY-001','crew_morale'=>100,'enforcer_morale'=>100];
$good=[0,1000,$state,F::STOCK,$events,[1=>$initial,2=>['RES-002'=>[0,2,2]]],[],false];L::verify(...$good);
$bad=$good;$bad[4]=[0=>$events[0],2=>$events[1]];$bad[4][2]['revision']=2;need(rejects($bad),'sparse event keys');
$bad=$good;$bad[4][0]['id']=0;$bad[5][0]=$bad[5][1];unset($bad[5][1]);need(rejects($bad),'zero event id');
$bad=$good;$bad[4][0]['id']=-1;$bad[5][-1]=$bad[5][1];unset($bad[5][1]);need(rejects($bad),'negative event id');
$bad=$good;$bad[4][0]['id']='1';need(rejects($bad),'string event id');
$bad=$good;$bad[4][1]['id']=1;need(rejects($bad),'duplicate event id');
$results=[];
foreach (['scout-heavy','balanced','produce-heavy','casual-mixed'] as $profile) {
    $tot=[];$cash=[];$crew=[];$enforcers=[];$events=0;$digests=[];
    for ($seed=0;$seed<16;$seed++) {
        $r=simulate($seed,$profile);need($r===simulate($seed,$profile),'deterministic replay');
        foreach ($r['metrics'] as $k=>$v) { $tot[$k]=($tot[$k]??0)+$v; }
        $cash[]=$r['cash'];$crew[]=$r['crew'];$enforcers[]=$r['enforcers'];$events+=$r['events'];$digests[]=$r['digest'];
    }
    sort($cash);sort($crew);sort($enforcers);
    $results[$profile]=['totals'=>$tot,'medianCashCents'=>($cash[7]+$cash[8])/2,'medianCrew'=>($crew[7]+$crew[8])/2,'medianEnforcers'=>($enforcers[7]+$enforcers[8])/2,'events'=>$events,'traceHash'=>hash('sha256',implode('',$digests))];
}
echo json_encode(['seedsPerProfile'=>16,'slots'=>56,'profiles'=>$results,'eventIdentityChecks'=>5],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
