<?php
declare(strict_types=1);
foreach (['CheckedAmount','OrdinaryTurns','EmpireFixture','RewardPolicy','ScoutPolicy','IncomePolicy','ProductionPolicy','ConsumptionPolicy','RetentionPolicy','LedgerAudit','EquipmentInventory','PartialValuation'] as $name) { require __DIR__.'/../app/Domain/Empire/'.$name.'.php'; }
require __DIR__.'/../app/Domain/Rules/CanonicalJson.php';
foreach (['ResourceCatalog','CatalogFixture','PurchasePolicy','SalePolicy'] as $name) { require __DIR__.'/../app/Domain/Store/'.$name.'.php'; }
use App\Domain\Store\ResourceCatalog as Catalog;
use App\Domain\Store\PurchasePolicy as Buy;
use App\Domain\Store\SalePolicy as Sell;
use App\Domain\Empire\EquipmentInventory as Equipment;
use App\Domain\Empire\PartialValuation as Worth;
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
    $events=[];$deltas=[];$rewards=[];$scouts=[];$incomes=[];$productions=[];$consumptions=[];$departures=[];$buys=[];$sales=[];
    $m=['actions'=>0,'turns'=>0,'gross'=>0,'paid'=>0,'retained'=>0,'produced'=>0,'demand'=>0,'used'=>0,'shortage'=>0,'shortageActions'=>0,'crewDeparted'=>0,'enforcerDeparted'=>0,'crewMoraleSum'=>0,'enforcerMoraleSum'=>0,'checkpoints'=>0,'granted'=>0,'discarded'=>0,'rewardTurns'=>0,'crewRecruited'=>0,'enforcersRecruited'=>0,'purchases'=>0,'sales'=>0,'purchaseCost'=>0,'saleProceeds'=>0,'unaffordableRefills'=>0,'refillAttempts'=>0,'actionCrewMorale'=>0,'actionEnforcerMorale'=>0,'equipmentCoverageSum'=>0,'minCash'=>10000];
    $id=event($events,'initialize',0,0,0);
    foreach (['RES-001'=>$cash,'RES-002'=>$turns]+$stock as $asset=>$v) { $deltas[$id][$asset]=[0,$v,$v]; }
    $hash=Buy::catalogHash();$catalog=Catalog::entries(Catalog::JULY);
    $trade=function(string $kind,string $asset,int $quantity,int $now) use (&$events,&$deltas,&$buys,&$sales,&$stock,&$cash,&$cm,&$em,&$boundary,&$m,$pay,$hash,$catalog): void {
        $before=Worth::project($cash,$stock);$oldCash=$cash;$oldStock=$stock[$asset];
        $item=$catalog[$asset];$q=($kind==='purchase'?Buy::settle($cash,$stock,$pay,$cm,$em,$hash,$item['store'],$asset,$quantity):Sell::settle($cash,$stock,$pay,$cm,$em,$hash,$item['store'],$asset,$quantity));
        $id=event($events,$kind,$now,$boundary,$boundary);
        $q+=['request_id'=>'store-request-0000-'.$id,'requested_revision'=>$id-2,'result_revision'=>$id-1,'occurred_epoch'=>$now];
        if ($kind==='purchase') { $buys[$id]=$q;++$m['purchases'];$m['purchaseCost']+=$q['cost_cents']; }
        else { $sales[$id]=$q;++$m['sales'];$m['saleProceeds']+=$q['proceeds_cents']; }
        $cash=$q['cash_after'];$stock[$asset]=$q['stock_after'];$cm=$q['crew_morale_after'];$em=$q['enforcer_morale_after'];
        $deltas[$id]=['RES-001'=>[$oldCash,$cash,$cash-$oldCash],$asset=>[$oldStock,$stock[$asset],$stock[$asset]-$oldStock]];
        $after=Worth::project($cash,$stock);need($after['partial_net_worth_cents']-$before['partial_net_worth_cents']===$cash-$oldCash+($stock[$asset]-$oldStock)*(Worth::UNIT_CENTS[$asset]??0),'store valuation conservation');
        $m['minCash']=min($m['minCash'],$cash);
    };
    $refill=function(int $t,int $now) use (&$stock,&$cash,&$m,&$carry,$catalog,$trade): void {
        $crew=$stock['RES-003'];$enforcers=$stock['RES-004'];
        $targets=['RES-005'=>10*$crew,'RES-006'=>$crew,'RES-007'=>$enforcers];
        foreach ($targets as $asset=>$reserve) { $targets[$asset]=$reserve+C::flow(0,$asset==='RES-007'?$enforcers:$crew,$t,$carry[$asset])['demand']; }
        // Sell surplus goods above the current reserve and upcoming demand; no future RNG knowledge.
        if ($stock['RES-006']>$targets['RES-006']) { $trade('sale','RES-006',min(Sell::MAX_QUANTITY,$stock['RES-006']-$targets['RES-006']),$now); }
        $targets['RES-010']=max(0,$enforcers-($stock['RES-011']+$stock['RES-012']+$stock['RES-013']));
        foreach ($targets as $asset=>$target) {
            $missing=max(0,$target-$stock[$asset]);if ($missing===0) { continue; }
            ++$m['refillAttempts'];$q=min($missing,Buy::MAX_QUANTITY,intdiv($cash,$catalog[$asset]['buy']));
            if ($q<$missing) { ++$m['unaffordableRefills']; }
            if ($q>0) { $trade('purchase',$asset,$q,$now); }
        }
    };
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
            $t=min($profile==='active-frequent'?15:30,$turns); $refill($t,$now); $pc=$stock['RES-003'];$pe=$stock['RES-004'];$inc=I::settle($cash,$pc,$t,$pay);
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
            $m['shortageActions']+=(int)($short>0);$cm=$c['crew_after'];$em=$c['enforcer_after'];$m['actionCrewMorale']+=$cm;$m['actionEnforcerMorale']+=$em;$m['equipmentCoverageSum']+=Equipment::project($stock)['equipment_coverage_percent'];++$batch;
        }
        $activity=$id;$d=R::settle($stock,$pay,$cm,$em);$id=event($events,'depart',$now,$boundary,$boundary);$departures[$id]=['activity_event_id'=>$activity,'checkpoint_slot'=>R::slot(0,$end,$now),'requested_revision'=>$id-2,'result_revision'=>$id-1,'payload'=>$d];
        foreach (['RES-003'=>$d['crew_after'],'RES-004'=>$d['enforcers_after']] as $asset=>$v) { $deltas[$id][$asset]=[$stock[$asset],$v,$v-$stock[$asset]];$stock[$asset]=$v; }
        $m['crewDeparted']+=$d['crew_departed'];$m['enforcerDeparted']+=$d['enforcers_departed'];$cm=$d['crew_morale_after'];$em=$d['enforcer_morale_after'];$m['crewMoraleSum']+=$cm;$m['enforcerMoraleSum']+=$em;++$m['checkpoints'];
    }
    $state=['revision'=>count($events)-1,'cash_cents'=>$cash,'turns'=>$turns,'turn_boundary'=>$boundary,'payout_percent'=>$pay,'city_id'=>'CITY-001','crew_morale'=>$cm,'enforcer_morale'=>$em];
    $args=[0,$end,$state,$stock,$events,$deltas,$rewards,true,$scouts,true,$incomes,true,$productions,true,$consumptions,true,$departures,true,$buys,true,$sales,true];L::verify(...$args);
    need($cash===10000+$m['retained']-$m['purchaseCost']+$m['saleProceeds'] && $m['gross']===$m['paid']+$m['retained'] && $m['demand']===$m['used']+$m['shortage'],'round totals');
    need($turns===$m['granted']+$m['rewardTurns']-$m['turns'] && $stock['RES-003']===1+$m['crewRecruited']-$m['crewDeparted'] && $stock['RES-004']===1+$m['enforcersRecruited']-$m['enforcerDeparted'],'population and turns');
    return ['metrics'=>$m,'cash'=>$cash,'worth'=>Worth::project($cash,$stock)['partial_net_worth_cents'],'crew'=>$stock['RES-003'],'enforcers'=>$stock['RES-004'],'events'=>count($events),'digest'=>hash('sha256',serialize($args))];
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
foreach ([0.5,'0',false,null] as $epoch) { $bad=$good;$bad[4][0]['occurred_epoch']=$epoch;need(rejects($bad),'noninteger epoch'); }
$results=[];$bySeed=[];
foreach (['scout-heavy','balanced','produce-heavy','casual-mixed','active-frequent'] as $profile) {
    $tot=[];$cash=[];$worth=[];$crew=[];$enforcers=[];$minCash=[];$events=0;$digests=[];
    for ($seed=0;$seed<16;$seed++) {
        $r=simulate($seed,$profile);need($r===simulate($seed,$profile),'deterministic replay');
        foreach ($r['metrics'] as $k=>$v) { $tot[$k]=($tot[$k]??0)+$v; }
        $cash[]=$r['cash'];$minCash[]=$r['metrics']['minCash'];$worth[]=$r['worth'];$bySeed[$seed][]=$r['worth'];$crew[]=$r['crew'];$enforcers[]=$r['enforcers'];$events+=$r['events'];$digests[]=$r['digest'];
    }
    unset($tot['minCash']);
    sort($cash);sort($worth);sort($crew);sort($enforcers);
    $results[$profile]=['totals'=>$tot,'medianCashCents'=>($cash[7]+$cash[8])/2,'minimumCashCents'=>min($minCash),'zeroCashHistoryCount'=>count(array_filter($minCash,fn($v)=>$v===0)),'medianPartialWorthCents'=>($worth[7]+$worth[8])/2,'zeroCrewEndCount'=>count(array_filter($crew,fn($v)=>$v===0)),'medianCrew'=>($crew[7]+$crew[8])/2,'medianEnforcers'=>($enforcers[7]+$enforcers[8])/2,'events'=>$events,'traceHash'=>hash('sha256',implode('',$digests))];
}
$sum=[];foreach ($results as $r) { foreach ($r['totals'] as $k=>$v) { $sum[$k]=($sum[$k]??0)+$v; } }
$ginis=[];foreach ($bySeed as $values) { $diff=0;foreach ($values as $a) { foreach ($values as $b) { $diff+=abs($a-$b); } } $ginis[]=$diff/(2*count($values)*array_sum($values)); }sort($ginis);
$scout=$results['scout-heavy']['medianPartialWorthCents'];$producer=$results['produce-heavy']['medianPartialWorthCents'];
$metrics=['shortageActionRate'=>$sum['shortageActions']/$sum['actions'],'unmetDemandRate'=>$sum['shortage']/$sum['demand'],'meanCrewMorale'=>$sum['actionCrewMorale']/$sum['actions'],'meanEnforcerMorale'=>$sum['actionEnforcerMorale']/$sum['actions'],'activeCasualMedianRatio'=>$results['balanced']['medianPartialWorthCents']/$results['casual-mixed']['medianPartialWorthCents'],'scoutProducerMedianRatio'=>$scout/$producer,'medianGini'=>($ginis[7]+$ginis[8])/2,'zeroCrewEndRate'=>array_sum(array_column($results,'zeroCrewEndCount'))/80];
echo json_encode(['seedsPerProfile'=>16,'slots'=>56,'profiles'=>$results,'eventIdentityChecks'=>9,'screenMetrics'=>$metrics],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
