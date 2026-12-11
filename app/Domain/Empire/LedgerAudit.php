<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** Strict replay of the closed-development empire event formats, not a live resolver. */
final class LedgerAudit
{
    public static function verify(int $start,int $end,array $state,array $stock,array $events,array $deltas,array $receipts,bool $rewards,array $scouts=[],bool $scouting=false,array $incomes=[],bool $incomeEnabled=false,array $productions=[],bool $productionEnabled=false,array $consumptions=[],bool $consumptionEnabled=false,array $departures=[],bool $retentionEnabled=false,array $purchases=[],bool $purchaseEnabled=false,array $sales=[],bool $saleEnabled=false,array $skirmishes=[]): void
    {
        self::need($start>=0 && $start<$end && $end<=OrdinaryTurns::MAX_EPOCH && count($events)>0 && array_is_list($events),'schedule/events');
        $expected=EmpireFixture::STOCK;
        $amounts=['RES-001'=>10000,'RES-002'=>0]+$expected;
        $boundary=$start; $payout=35; $previousTime=$start; $previousKind='';
        $crewMorale=100; $enforcerMorale=100; $carry=['RES-005'=>0,'RES-006'=>0,'RES-007'=>0]; $pending=null;
        $usedSlots=[]; $usedEncounters=[]; $lastActivity=null; $seenEvents=[];
        $usedRequests=[]; $usedLogins=[]; $poll=false;
        foreach ($events as $revision=>$event) {
            $id=$event['id']; $kind=$event['kind']; $now=$event['occurred_epoch'];
            self::need(is_int($id) && $id>0 && !isset($seenEvents[$id]),'event identity');
            $seenEvents[$id]=true;
            self::need(is_int($now) && $event['revision']===$revision && $now>=$previousTime && $now<$end && $event['boundary_before']===$boundary,'event order/time');
            $changes=$deltas[$id]??[]; $receipt=$receipts[$id]??null;
            unset($deltas[$id],$receipts[$id]);
            $wanted=[];
            self::need($pending===null ? $kind!=='consume' : $kind==='consume','paired consumption event');
            $preCrew=$amounts['RES-003']; $preEnforcers=$amounts['RES-004'];
            if ($revision===0) {
                self::need($kind==='initialize' && $receipt===null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'initial event');
                foreach ($amounts as $asset=>$quantity) { $wanted[$asset]=[0,$quantity,$quantity]; }
            } elseif ($kind==='ordinary_turns') {
                $next=OrdinaryTurns::reconcile($amounts['RES-002'],$boundary,$now);
                self::need($receipt===null && $next['intervals']>0 && $event['intervals']===$next['intervals'] && $event['discarded_turns']===$next['discarded'] && $event['boundary_after']===$next['boundary'],'ordinary event');
                $wanted['RES-002']=[$amounts['RES-002'],$next['balance'],$next['granted']];
                $amounts['RES-002']=$next['balance']; $boundary=$next['boundary'];
            } elseif ($kind==='produce') {
                $q=$productions[$id]??null; unset($productions[$id]);
                self::need($productionEnabled && $incomeEnabled && $receipt===null && $q!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'production event');
                self::need(RewardPolicy::validRequest($q['request_id']) && !isset($usedRequests[$q['request_id']]) && $q['result_revision']===$revision && $q['occurred_epoch']===$now && ($q['requested_revision']===$revision-1 || ($q['requested_revision']===$revision-2 && $previousKind==='ordinary_turns')),'production identity');
                $usedRequests[$q['request_id']]=true;
                $out=ProductionPolicy::settle($amounts['RES-002'],$amounts['RES-006'],$amounts['RES-004'],$enforcerMorale,$q['spent_turns']);
                $income=IncomePolicy::settle($amounts['RES-001'],$amounts['RES-003'],$q['spent_turns'],$payout);
                self::need($q['pre_enforcers']===$amounts['RES-004'] && $q['pre_morale']===$enforcerMorale && $q['rate_hundredths']===100 && $q['produced']===$out['produced'],'production arithmetic');
                self::need($q['pre_crew']===$amounts['RES-003'] && $q['payout_percent']===$payout && $q['rate_cents']===250 && $q['gross_cents']===$income['gross'] && $q['crew_share_cents']===$income['crew_share'] && $q['retained_cents']===$income['retained'] && $q['cash_before']===$amounts['RES-001'] && $q['cash_after']===$income['cash'],'production income');
                foreach (['RES-001'=>$income['cash'],'RES-002'=>$out['turns'],'RES-006'=>$out['goods']] as $asset=>$value) {
                    $wanted[$asset]=[$amounts[$asset],$value,$value-$amounts[$asset]];
                    $amounts[$asset]=$value;
                }
                $expected['RES-006']=$out['goods'];
            } elseif ($kind==='scout') {
                self::need($scouting && $receipt===null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'scout event');
                $q=$scouts[$id]??null; unset($scouts[$id]);
                self::need($q!==null && RewardPolicy::validRequest($q['request_id']) && !isset($usedRequests[$q['request_id']]) && $q['result_revision']===$revision && $q['occurred_epoch']===$now && ($q['requested_revision']===$revision-1 || ($q['requested_revision']===$revision-2 && $previousKind==='ordinary_turns')),'scout receipt');
                $usedRequests[$q['request_id']]=true;
                $draw=ScoutPolicy::recruit($q['district'],$q['spent_turns'],$q['seed']);
                $after=ScoutPolicy::settle($amounts['RES-002'],$amounts['RES-003'],$amounts['RES-004'],$q['spent_turns'],$draw);
                self::need($q['crew_recruited']===$draw['crew'] && $q['enforcers_recruited']===$draw['enforcers'],'scout random replay');
                if ($incomeEnabled) {
                    $income=$incomes[$id]??null; unset($incomes[$id]);
                    $computed=IncomePolicy::settle($amounts['RES-001'],$amounts['RES-003'],$q['spent_turns'],$payout);
                    self::need($income!==null && $income['pre_crew']===$amounts['RES-003'] && $income['spent_turns']===$q['spent_turns'] && $income['payout_percent']===$payout && $income['rate_cents']===IncomePolicy::RATE_CENTS && $income['gross_cents']===$computed['gross'] && $income['crew_share_cents']===$computed['crew_share'] && $income['retained_cents']===$computed['retained'] && $income['cash_before']===$amounts['RES-001'] && $income['cash_after']===$computed['cash'],'income receipt');
                    $wanted['RES-001']=[$amounts['RES-001'],$computed['cash'],$computed['retained']];
                    $amounts['RES-001']=$computed['cash'];
                }
                foreach (['RES-002'=>'turns','RES-003'=>'crew','RES-004'=>'enforcers'] as $asset=>$key) {
                    $wanted[$asset]=[$amounts[$asset],$after[$key],$after[$key]-$amounts[$asset]];
                    $amounts[$asset]=$after[$key];
                }
                $expected['RES-003']=$after['crew']; $expected['RES-004']=$after['enforcers'];
            } elseif ($kind==='consume') {
                $c=$consumptions[$id]??null; unset($consumptions[$id]);
                self::need($consumptionEnabled && $pending!==null && $c!==null && $receipt===null && $c['action_event_id']===$pending['id'] && $c['result_revision']===$revision && $now===$pending['now'] && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'consumption identity');
                $computed=ConsumptionPolicy::settle($expected,$carry,$pending['crew'],$pending['enforcers'],$pending['turns'],$payout,$crewMorale,$enforcerMorale);
                self::need($c['payload']===$computed,'consumption receipt');
                foreach ($computed['flows'] as $asset=>$flow) {
                    $wanted[$asset]=[$amounts[$asset],$flow['stock_after'],-$flow['used']];
                    $amounts[$asset]=$expected[$asset]=$flow['stock_after']; $carry[$asset]=$flow['carry_after'];
                }
                $crewMorale=$computed['crew_after']; $enforcerMorale=$computed['enforcer_after']; $pending=null; $lastActivity=['id'=>$id,'now'=>$now];
            } elseif ($kind==='purchase') {
                $q=$purchases[$id]??null; unset($purchases[$id]);
                self::need($purchaseEnabled && $consumptionEnabled && $receipt===null && $q!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'purchase event');
                self::need(RewardPolicy::validRequest($q['request_id']) && !isset($usedRequests[$q['request_id']]) && $q['requested_revision']===$revision-1 && $q['result_revision']===$revision && $q['occurred_epoch']===$now,'purchase identity');
                $usedRequests[$q['request_id']]=true;
                $out=\App\Domain\Store\PurchasePolicy::settle($amounts['RES-001'],$expected,$payout,$crewMorale,$enforcerMorale,$q['catalog_hash'],$q['store_id'],$q['resource_id'],$q['quantity']);
                foreach ($out as $key=>$value) { self::need(($q[$key]??null)===$value,'purchase receipt'); }
                $asset=$out['resource_id'];
                $wanted=['RES-001'=>[$amounts['RES-001'],$out['cash_after'],-$out['cost_cents']],$asset=>[$amounts[$asset],$out['stock_after'],$out['quantity']]];
                $amounts['RES-001']=$out['cash_after']; $amounts[$asset]=$expected[$asset]=$out['stock_after'];
                $crewMorale=$out['crew_morale_after']; $enforcerMorale=$out['enforcer_morale_after'];
            } elseif ($kind==='sale') {
                $q=$sales[$id]??null; unset($sales[$id]);
                self::need($saleEnabled && $consumptionEnabled && $receipt===null && $q!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'sale event');
                self::need(RewardPolicy::validRequest($q['request_id']) && !isset($usedRequests[$q['request_id']]) && $q['requested_revision']===$revision-1 && $q['result_revision']===$revision && $q['occurred_epoch']===$now,'sale identity');
                $usedRequests[$q['request_id']]=true;
                $out=\App\Domain\Store\SalePolicy::settle($amounts['RES-001'],$expected,$payout,$crewMorale,$enforcerMorale,$q['catalog_hash'],$q['store_id'],$q['resource_id'],$q['quantity']);
                foreach ($out as $key=>$value) { self::need(($q[$key]??null)===$value,'sale receipt'); }
                $asset=$out['resource_id'];
                $wanted=['RES-001'=>[$amounts['RES-001'],$out['cash_after'],$out['proceeds_cents']],$asset=>[$amounts[$asset],$out['stock_after'],-$out['quantity']]];
                $amounts['RES-001']=$out['cash_after']; $amounts[$asset]=$expected[$asset]=$out['stock_after'];
                $crewMorale=$out['crew_morale_after']; $enforcerMorale=$out['enforcer_morale_after'];
            } elseif ($kind==='skirmish_test') {
                $q=$skirmishes[$id]??null; unset($skirmishes[$id]);
                self::need($saleEnabled && $receipt===null && $q!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'synthetic skirmish event');
                $enc=$q['encounter'];
                self::need(!isset($usedEncounters[$enc['id']]) && $enc['occurred_epoch']>=$previousTime,'skirmish encounter identity/time');
                $out=\App\Domain\Competition\SkirmishPolicy::settle($amounts['RES-002'],$expected['RES-009'],$revision-1,$enc['target_revision'],$enc,$now,$q['resolution_hash']);
                foreach ($out as $key=>$value) { self::need(($q[$key]??null)===$value,'skirmish outcome receipt'); }
                if (array_key_exists('participation_version',$q) || array_key_exists('participation',$q) || array_key_exists('target_history',$q)) { \App\Domain\Competition\ParticipationPolicy::verify($q,$expected); }
                $usedEncounters[$enc['id']]=true;
                $wanted['RES-002']=[$amounts['RES-002'],$out['turn_after'],-2];
                $amounts['RES-002']=$out['turn_after'];
            } elseif ($kind==='depart') {
                $q=$departures[$id]??null; unset($departures[$id]);
                self::need($retentionEnabled && $consumptionEnabled && $receipt===null && $q!==null && $lastActivity!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'departure event');
                $slot=RetentionPolicy::slot($start,$end,$now);
                self::need(!isset($usedSlots[$slot]) && $q['checkpoint_slot']===$slot && $q['activity_event_id']===$lastActivity['id'] && RetentionPolicy::slot($start,$end,$lastActivity['now'])===$slot && $q['requested_revision']===$revision-1 && $q['result_revision']===$revision,'departure checkpoint');
                $usedSlots[$slot]=true;
                $out=RetentionPolicy::settle($expected,$payout,$crewMorale,$enforcerMorale);
                self::need($q['payload']===$out,'departure receipt');
                foreach (['RES-003'=>$out['crew_after'],'RES-004'=>$out['enforcers_after']] as $asset=>$value) {
                    $wanted[$asset]=[$amounts[$asset],$value,$value-$amounts[$asset]];
                    $amounts[$asset]=$expected[$asset]=$value;
                }
                $crewMorale=$out['crew_morale_after']; $enforcerMorale=$out['enforcer_morale_after'];
            } else {
                $type=match($kind) {'reward_inactivity'=>'inactivity','reward_poll'=>'poll','payout_preference'=>'payout',default=>throw new \DomainException('Unknown event.')};
                self::need($rewards && $receipt!==null && $event['intervals']===0 && $event['discarded_turns']===0 && $event['boundary_after']===$boundary,'reward event');
                $request=$receipt['request_id']; $base=$receipt['requested_revision'];
                self::need(RewardPolicy::validRequest($request) && !isset($usedRequests[$request]) && $receipt['kind']===$type && $receipt['result_revision']===$revision && $receipt['occurred_epoch']===$now && ($base===$revision-1 || ($base===$revision-2 && $previousKind==='ordinary_turns')),'receipt identity');
                $usedRequests[$request]=true;
                self::need($receipt['turn_before']===$amounts['RES-002'] && $receipt['payout_before']===$payout,'receipt before');
                if ($type==='payout') {
                    self::need($receipt['login_event_id']===null && $receipt['eligible_epoch']===$now && RewardPolicy::validPayout($receipt['payout_after']) && $receipt['payload']===(string)$receipt['payout_after'],'payout receipt');
                    $payout=$receipt['payout_after']; $g=['nominal'=>0,'granted'=>0,'discarded'=>0,'balance'=>$amounts['RES-002']];
                } else {
                    if ($type==='poll') {
                        self::need(!$poll && $receipt['login_event_id']===null && $receipt['eligible_epoch']===$now && RewardPolicy::validChoice($receipt['payload']),'poll receipt'); $poll=true;
                    } else {
                        $login=$receipt['login_event_id'];
                        self::need(is_int($login) && $login>0 && !isset($usedLogins[$login]) && $receipt['payload']==='' && $receipt['eligible_epoch']>=$start && $receipt['eligible_epoch']<=$now,'inactivity receipt'); $usedLogins[$login]=true;
                    }
                    $g=RewardPolicy::grant($amounts['RES-002'],$type);
                    $wanted['RES-002']=[$amounts['RES-002'],$g['balance'],$g['granted']];
                    $amounts['RES-002']=$g['balance'];
                }
                self::need($receipt['payout_after']===$payout && $receipt['turn_after']===$g['balance'] && $receipt['nominal']===$g['nominal'] && $receipt['granted']===$g['granted'] && $receipt['discarded']===$g['discarded'],'receipt arithmetic');
            }
            if ($consumptionEnabled && in_array($kind,['scout','produce'],true)) { $pending=['id'=>$id,'now'=>$now,'crew'=>$preCrew,'enforcers'=>$preEnforcers,'turns'=>$q['spent_turns']]; }
            ksort($wanted); ksort($changes);
            self::need($wanted===$changes,'asset delta mismatch');
            $previousKind=$kind; $previousTime=$now;
        }
        ksort($stock); ksort($expected);
        self::need($deltas===[] && $receipts===[] && $scouts===[] && $incomes===[] && $productions===[] && $consumptions===[] && $departures===[] && $purchases===[] && $sales===[] && $skirmishes===[] && $pending===null && $stock===$expected,'orphan ledger/inventory');
        self::need($state['revision']===count($events)-1 && $state['cash_cents']===$amounts['RES-001'] && $state['turns']===$amounts['RES-002'] && $state['turn_boundary']===$boundary && $state['payout_percent']===$payout,'snapshot mismatch');
        self::need($state['city_id']==='CITY-001' && $state['crew_morale']===$crewMorale && $state['enforcer_morale']===$enforcerMorale,'fixture identity');
    }

    private static function need(bool $condition,string $reason): void
    {
        if (!$condition) { throw new \DomainException('Empire ledger rejected: '.$reason); }
    }
}
