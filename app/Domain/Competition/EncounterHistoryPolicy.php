<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Empire\CheckedAmount;
use App\Domain\Rounds\RoundPolicy;

/** Participant-scoped references only; never counterattack authorization. */
final class EncounterHistoryPolicy
{
    public const MAX_PAGE=25;
    public const DIRECTIONS=['all','incoming','outgoing'];

    public static function validPage(int $after,int $limit,string $direction): bool
    {
        return $after>=0 && $limit>=1 && $limit<=self::MAX_PAGE && in_array($direction,self::DIRECTIONS,true);
    }

    public static function project(int $round,int $viewer,array $enc,?array $out,int $actorRevision,int $targetRevision,int $start,int $end,int $now,string $state): array
    {
        foreach (['id','round_id','actor_empire_id','target_empire_id','actor_revision','target_revision','occurred_epoch','turn_cost_reference','turns_charged'] as $key) {
            if (!is_int($enc[$key]??null)) { throw new \DomainException('Invalid encounter history identity.'); }
        }
        if ($round<=0 || $viewer<=0 || $enc['id']<=0 || $enc['round_id']!==$round || min($enc['actor_empire_id'],$enc['target_empire_id'])<=0 || $enc['actor_empire_id']===$enc['target_empire_id']
            || !in_array($viewer,[$enc['actor_empire_id'],$enc['target_empire_id']],true) || !is_string($enc['category']??null) || !isset(EncounterPolicy::CATEGORIES[$enc['category']])
            || ($enc['competition_hash']??null)!==EncounterFixture::hash() || ($enc['economy_hash']??null)!==EncounterFixture::manifest()->economyHash
            || ($enc['record_status']??null)!=='UNSETTLED' || $enc['turn_cost_reference']!==EncounterPolicy::COST || $enc['turns_charged']!==0
            || !in_array($state,['ACTIVE','CLOSING','FINALIZED','ARCHIVED'],true) || $start<0 || $start>=$end || $enc['occurred_epoch']<$start || $now>RoundPolicy::MAX_EPOCH) { throw new \DomainException('Invalid encounter history scope.'); }
        $status=EncounterPolicy::lifecycle($enc['occurred_epoch'],$now,$end,$state,$enc['actor_revision'],$enc['target_revision'],$actorRevision,$targetRevision);
        $ref=null;
        if ($out!==null) {
            foreach (['round_id','empire_id','event_id','encounter_id','target_empire_id','target_revision','requested_revision','result_revision','occurred_epoch','turn_cost','participation_version'] as $key) {
                if (!is_int($out[$key]??null)) { throw new \DomainException('Invalid outcome reference identity.'); }
            }
            if ($enc['category']!=='PVP-001' || $out['round_id']!==$round || $out['empire_id']!==$enc['actor_empire_id'] || $out['encounter_id']!==$enc['id'] || $out['event_id']<=0
                || $out['target_empire_id']!==$enc['target_empire_id'] || $out['target_revision']!==$enc['target_revision'] || $out['requested_revision']!==$enc['actor_revision']
                || $out['result_revision']!==CheckedAmount::add($enc['actor_revision'],1) || $actorRevision<$out['result_revision'] || $out['occurred_epoch']<$enc['occurred_epoch'] || $out['occurred_epoch']>=$end || $out['occurred_epoch']>$now
                || ($out['resolution_hash']??null)!==SkirmishFixture::hash() || ($out['outcome']??null)!=='TEST_NO_EFFECT' || $out['turn_cost']!==2 || !in_array($out['participation_version'],[0,1],true)) { throw new \DomainException('Invalid outcome reference.'); }
            $status='TEST_SETTLED';
            $ref=['event_id'=>$out['event_id'],'result_revision'=>$out['result_revision'],'occurred_epoch'=>$out['occurred_epoch'],'resolution_hash'=>$out['resolution_hash'],'outcome'=>$out['outcome'],'participation_version'=>$out['participation_version']];
        }
        $incoming=$enc['target_empire_id']===$viewer;
        return ['encounter_id'=>$enc['id'],'direction'=>$incoming?'incoming':'outgoing','opponent_empire_id'=>$incoming?$enc['actor_empire_id']:$enc['target_empire_id'],
            'category'=>$enc['category'],'occurred_epoch'=>$enc['occurred_epoch'],'actor_revision'=>$enc['actor_revision'],'target_revision'=>$enc['target_revision'],
            'status'=>$status,'outcome_reference'=>$ref,'settlement_allowed'=>false,'counterattack_allowed'=>false];
    }

    public static function page(array $items,int $after,int $limit,string $direction): array
    {
        if (!self::validPage($after,$limit,$direction) || !array_is_list($items) || count($items)>$limit+1) { throw new \DomainException('Invalid history page.'); }
        $last=$after;
        foreach ($items as $item) {
            if (!is_int($item['encounter_id']??null) || $item['encounter_id']<=$last || !in_array($item['direction']??null,['incoming','outgoing'],true) || ($direction!=='all' && $item['direction']!==$direction)) { throw new \DomainException('Invalid history order.'); }
            $last=$item['encounter_id'];
        }
        $more=count($items)>$limit;if ($more) { array_pop($items); }
        return ['items'=>$items,'next_after'=>$more?$items[count($items)-1]['encounter_id']:null,'counterattack_allowed'=>false];
    }

    /** Validate only a reference to a settled incoming test encounter, never timing or eligibility. */
    public static function counterReference(array $item,int $viewerRevision,int $opponentRevision,int $expectedViewer,int $expectedOpponent,bool $active): ?array
    {
        if (!$active || min($viewerRevision,$opponentRevision,$expectedViewer,$expectedOpponent)<0 || $viewerRevision!==$expectedViewer || $opponentRevision!==$expectedOpponent
            || ($item['direction']??null)!=='incoming' || ($item['status']??null)!=='TEST_SETTLED' || ($item['category']??null)!=='PVP-001'
            || ($item['settlement_allowed']??null)!==false || ($item['counterattack_allowed']??null)!==false
            || !is_int($item['encounter_id']??null) || $item['encounter_id']<=0 || !is_int($item['opponent_empire_id']??null) || $item['opponent_empire_id']<=0
            || !is_array($item['outcome_reference']??null) || !is_int($item['outcome_reference']['event_id']??null) || $item['outcome_reference']['event_id']<=0
            || ($item['outcome_reference']['outcome']??null)!=='TEST_NO_EFFECT' || ($item['outcome_reference']['resolution_hash']??null)!==SkirmishFixture::hash()) { return null; }
        return ['encounter_id'=>$item['encounter_id'],'outcome_event_id'=>$item['outcome_reference']['event_id'],'opponent_empire_id'=>$item['opponent_empire_id'],
            'viewer_revision'=>$viewerRevision,'opponent_revision'=>$opponentRevision,'historical_reset_approx_seconds'=>EncounterFixture::manifest()->counterResetApproxSeconds,
            'exact_reset_seconds'=>null,'eligibility'=>null,'limit'=>null,'protection'=>null,'combat_effects'=>null,'reference_valid'=>true,'counterattack_allowed'=>false];
    }
}
