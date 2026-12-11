<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Empire\CheckedAmount;

final class SkirmishPolicy
{
    /** Deterministic test outcome independent of participant strength or RNG. */
    public static function settle(int $turns,int $vehicles,int $actorRevision,int $targetRevision,array $encounter,int $now,string $hash): array
    {
        if (!hash_equals(SkirmishFixture::hash(),$hash) || $encounter['category']!=='PVP-001'
            || !hash_equals(EncounterFixture::hash(),$encounter['competition_hash']) || $encounter['record_status']!=='UNSETTLED'
            || $encounter['turn_cost_reference']!==2 || $encounter['turns_charged']!==0
            || $actorRevision<0 || $targetRevision<0 || $encounter['actor_revision']!==$actorRevision || $encounter['target_revision']!==$targetRevision
            || !is_int($encounter['id']) || $encounter['id']<=0 || !is_int($encounter['target_empire_id']) || $encounter['target_empire_id']<=0
            || !is_int($encounter['occurred_epoch']) || $encounter['occurred_epoch']<0 || $now<$encounter['occurred_epoch'] || $vehicles<1) {
            throw new \DomainException('Synthetic skirmish settlement denied.');
        }
        return ['encounter_id'=>$encounter['id'],'target_empire_id'=>$encounter['target_empire_id'],'target_revision'=>$targetRevision,
            'requested_revision'=>$actorRevision,'result_revision'=>CheckedAmount::add($actorRevision,1),'occurred_epoch'=>$now,
            'resolution_hash'=>$hash,'outcome'=>'TEST_NO_EFFECT','turn_cost'=>2,'turn_before'=>$turns,'turn_after'=>EncounterPolicy::remaining($turns)];
    }
}
