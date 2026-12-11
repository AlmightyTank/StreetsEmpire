<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Empire\CheckedAmount;
use App\Domain\Empire\RewardPolicy;
use App\Domain\Rounds\RoundPolicy;

/** Pure test preflight, never a playable encounter authorization. */
final class EncounterPolicy
{
    public const COST=2;
    public const CATEGORIES=['PVP-001'=>'Skirmish','PVP-002'=>'Cash Raid','PVP-003'=>'Vehicle Raid','PVP-004'=>'Sabotage','PVP-005'=>'Recruitment Contest'];

    public static function remaining(int $turns): int
    {
        if ($turns>RewardPolicy::CAP) { throw new \DomainException('Invalid encounter balance.'); }
        return CheckedAmount::subtract($turns,self::COST);
    }

    public static function eligible(int $round,string $state,int $start,int $end,int $now,array $actor,array $target,string $category,string $request,int $actorRevision,int $targetRevision,int $vehicles): bool
    {
        return $round>0 && $start>=0 && $start<$end && $end<=RoundPolicy::MAX_EPOCH
            && RoundPolicy::actionWindow($state,$now,$start,$end)
            && isset(self::CATEGORIES[$category]) && RewardPolicy::validRequest($request)
            && $actor['round']===$round && $target['round']===$round
            && $actor['id']>0 && $target['id']>0 && $actor['id']!==$target['id']
            && $actor['account']>0 && $target['account']>0 && $actor['account']!==$target['account']
            && $actor['active']===true && $target['active']===true
            && $actorRevision>=0 && $targetRevision>=0 && $actor['revision']===$actorRevision && $target['revision']===$targetRevision
            && is_int($actor['turns']) && $actor['turns']>=self::COST && $actor['turns']<=RewardPolicy::CAP
            && $vehicles>=0 && ($category!=='PVP-001' || $vehicles>=1);
    }

    public static function replayMatches(array $record,int $target,string $category,int $actorRevision,int $targetRevision,string $hash): bool
    {
        return $record['target_empire_id']===$target && $record['category']===$category
            && $record['actor_revision']===$actorRevision && $record['target_revision']===$targetRevision
            && hash_equals($record['competition_hash'],$hash);
    }

    public static function lifecycle(int $recorded,int $now,int $end,string $state,int $recordedActor,int $recordedTarget,int $actor,int $target): string
    {
        if ($recorded<0 || $recorded>=$end || $end>RoundPolicy::MAX_EPOCH || $now<$recorded || min($recordedActor,$recordedTarget,$actor,$target)<0 || $actor<$recordedActor || $target<$recordedTarget) { throw new \DomainException('Invalid encounter lifecycle.'); }
        if ($now>=$end || $state!=='ACTIVE') { return 'EXPIRED'; }
        return $actor!==$recordedActor || $target!==$recordedTarget?'STALE':'UNSETTLED';
    }

    public static function settlementAllowed(): bool { return false; }
}
