<?php
declare(strict_types=1);
namespace App\Domain\Alliance;

/** Deny-by-default synthetic capabilities; not historical gameplay authority. */
final class AdministrationPolicy
{
    public static function role(int $actor,int $founder,bool $currentMember): ?string
    {
        if (min($actor,$founder)<=0 || !$currentMember) { return null; }
        return $actor===$founder?'founder':'member';
    }

    public static function allows(string $action,?string $role): bool
    {
        return match($action) {
            'view_roster'=>in_array($role,['founder','member'],true),
            'issue_invitation','cancel_invitation','remove_member'=>$role==='founder',
            'leave'=>$role==='member',
            default=>false,
        };
    }

    public static function removalAllowed(int $actor,int $target,int $founder,bool $actorMember,bool $targetMember,int $revision): bool
    {
        return $target>0 && $target!==$actor && $target!==$founder && $targetMember && $revision>=0 && $revision<PHP_INT_MAX
            && self::allows('remove_member',self::role($actor,$founder,$actorMember));
    }

    /** Receipt validation against immutable founder identity and membership events. */
    public static function project(int $round,int $viewer,int $founder,array $receipt,array $joined,array $removed,int $start,int $end): ?array
    {
        foreach (['id','round_id','alliance_id','actor_id','target_id','round_revision','alliance_revision','actor_revision','target_revision','joined_event_id','removal_event_id','occurred_epoch'] as $key) {
            if (!is_int($receipt[$key]??null)) { throw new \DomainException('Malformed administration receipt'); }
        }
        $a=$receipt;
        if ($round<=0 || $a['round_id']!==$round || $start<0 || $end<=$start || $end>AlliancePolicy::MAX_EPOCH || $a['occurred_epoch']<$start || $a['occurred_epoch']>=$end
            || min($a['id'],$a['alliance_id'],$a['actor_id'],$a['target_id'],$a['joined_event_id'],$a['removal_event_id'])<=0
            || min($a['round_revision'],$a['actor_revision'],$a['target_revision'])<0 || !self::removalAllowed($a['actor_id'],$a['target_id'],$founder,true,true,$a['alliance_revision'])
            || ($a['action']??null)!=='remove_member' || !is_string($a['request_id']??null) || !AlliancePolicy::validRequest($a['request_id'])) { throw new \DomainException('Invalid administration scope'); }
        foreach ([$joined,$removed] as $e) {
            foreach (['id','round_id','alliance_id','empire_id','revision','round_revision','empire_revision','occurred_epoch'] as $key) {
                if (!is_int($e[$key]??null)) { throw new \DomainException('Malformed membership reference'); }
            }
            if ($e['round_id']!==$round || $e['alliance_id']!==$a['alliance_id'] || $e['empire_id']!==$a['target_id'] || min($e['revision'],$e['round_revision'],$e['empire_revision'])<0 || $e['occurred_epoch']<$start || $e['occurred_epoch']>=$end) { throw new \DomainException('Membership reference scope mismatch'); }
        }
        if ($joined['id']!==$a['joined_event_id'] || $removed['id']!==$a['removal_event_id'] || $joined['id']===$removed['id'] || ($joined['kind']??null)!=='fixture_join' || ($removed['kind']??null)!=='fixture_remove'
            || $joined['revision']>$a['alliance_revision'] || $removed['revision']!==$a['alliance_revision']+1 || $joined['occurred_epoch']>$a['occurred_epoch'] || $removed['occurred_epoch']<$a['occurred_epoch']
            || $joined['round_revision']>$a['round_revision'] || $joined['empire_revision']>$a['target_revision'] || $removed['round_revision']!==$a['round_revision'] || $removed['empire_revision']!==$a['target_revision'] || ($removed['request_id']??null)!=='admin-removal-event-'.$a['id']) { throw new \DomainException('Invalid removal settlement'); }
        if (!in_array($viewer,[$a['actor_id'],$a['target_id']],true)) { return null; }
        return ['id'=>$a['id'],'round_id'=>$round,'alliance_id'=>$a['alliance_id'],'actor_id'=>$a['actor_id'],'target_id'=>$a['target_id'],'action'=>'remove_member','alliance_revision'=>$removed['revision'],'occurred_epoch'=>$a['occurred_epoch'],'gameplay_allowed'=>false];
    }
}
