<?php
declare(strict_types=1);
namespace App\Domain\Alliance;

/** Synthetic visibility only. No combat or public publication capability. */
final class VisibilityPolicy
{
    public static function allows(string $action,?string $role): bool
    {
        return match($action) {
            'enemy_add','enemy_remove'=>$role==='founder',
            'roster','enemy_list','enemy_history','message_send','messages','notifications'=>in_array($role,['founder','member'],true),
            default=>false,
        };
    }
    public static function page(int $after,int $limit): bool { return $after>=0 && $limit>=1 && $limit<=25; }
    public static function message(string $body): bool { return preg_match('/\A[ -~]{1,500}\z/D',$body)===1 && trim($body)!==''; }
    public static function visibleSince(int $eventRevision,int $joinedRevision,?string $role): bool
    {
        return self::allows('messages',$role) && $joinedRevision>=0 && $eventRevision>=$joinedRevision;
    }
    public static function relationship(string $action,?string $role,int $actor,int $target,bool $targetMember,?int $activeIdentity,?int $expectedIdentity): bool
    {
        if (!self::allows($action,$role) || min($actor,$target)<=0 || $actor===$target) { return false; }
        return match($action) {
            'enemy_add'=>!$targetMember && $activeIdentity===null && $expectedIdentity===null,
            'enemy_remove'=>$activeIdentity!==null && $activeIdentity>0 && $expectedIdentity===$activeIdentity,
            default=>false,
        };
    }
    /** Validate a single immutable add/remove interval and its exact identity. */
    public static function replay(int $round,int $alliance,array $events,int $start,int $end): array
    {
        if (min($round,$alliance)<=0 || $start<0 || $end<=$start || $end>AlliancePolicy::MAX_EPOCH || !array_is_list($events) || count($events)<1 || count($events)>2) { throw new \DomainException('Invalid relationship stream'); }
        $root=null;$last=null;
        foreach ($events as $revision=>$e) {
            if (!is_array($e)) { throw new \DomainException('Invalid relationship event'); }
            foreach (['id','round_id','alliance_id','actor_id','target_id','relationship_id','relationship_revision','stream_revision','round_revision','alliance_revision','actor_revision','occurred_epoch'] as $k) {
                if (!is_int($e[$k]??null)) { throw new \DomainException('Invalid relationship field'); }
            }
            if ($e['round_id']!==$round || $e['alliance_id']!==$alliance || min($e['id'],$e['actor_id'],$e['target_id'],$e['relationship_id'])<=0 || $e['actor_id']===$e['target_id'] || $e['relationship_revision']!==$revision || min($e['stream_revision'],$e['round_revision'],$e['alliance_revision'],$e['actor_revision'])<0 || $e['occurred_epoch']<$start || $e['occurred_epoch']>=$end || !is_string($e['request_id']??null) || !AlliancePolicy::validRequest($e['request_id'])) { throw new \DomainException('Relationship scope mismatch'); }
            if ($revision===0) {
                if (($e['action']??null)!=='enemy_add' || $e['id']!==$e['relationship_id']) { throw new \DomainException('Invalid relationship root'); }
                $root=$e;
            } else {
                if (($e['action']??null)!=='enemy_remove' || $e['id']===$root['id'] || $e['relationship_id']!==$root['id'] || $e['target_id']!==$root['target_id'] || $e['actor_id']!==$root['actor_id'] || $e['request_id']===$root['request_id'] || $e['stream_revision']<=$root['stream_revision'] || $e['occurred_epoch']<$root['occurred_epoch'] || $e['round_revision']<$root['round_revision'] || $e['alliance_revision']<$root['alliance_revision'] || $e['actor_revision']<$root['actor_revision']) { throw new \DomainException('Invalid relationship closure'); }
            }
            $last=$e;
        }
        return ['relationship_id'=>$root['id'],'target_id'=>$root['target_id'],'active'=>$last['action']==='enemy_add','revision'=>$last['relationship_revision'],'gameplay_allowed'=>false];
    }
}
