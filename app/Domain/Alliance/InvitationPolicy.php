<?php
declare(strict_types=1);
namespace App\Domain\Alliance;

/** Synthetic lifecycle only; no historical admission permission. */
final class InvitationPolicy
{
    public const ACTIONS=['issue','accept','reject','cancel'];
    public static function allowed(string $action,int $actor,int $issuer,int $recipient,?string $status,int $count,bool $member): bool
    {
        if (min($actor,$issuer,$recipient)<=0 || $issuer===$recipient || $count<1 || $count>AlliancePolicy::CAP) { return false; }
        return match($action) {
            'issue'=>$status===null && $actor===$issuer && !$member && $count<AlliancePolicy::CAP,
            'accept'=>$status==='issue' && $actor===$recipient && !$member && $count<AlliancePolicy::CAP,
            'reject'=>$status==='issue' && $actor===$recipient,
            'cancel'=>$status==='issue' && $actor===$issuer,
            default=>false,
        };
    }
    public static function replay(int $round,array $events,int $start,int $end): array
    {
        if ($round<=0 || $start<0 || $end<=$start || $end>AlliancePolicy::MAX_EPOCH || !array_is_list($events) || count($events)<1 || count($events)>2) { throw new \DomainException('Invalid invitation stream'); }
        $root=null;$last=$start;$status=null;$join=null;
        foreach ($events as $rev=>$e) {
            if (!is_array($e)) { throw new \DomainException('Invalid invitation event'); }
            foreach (['id','round_id','invitation_id','alliance_id','issuer_id','recipient_id','actor_id','revision','round_revision','alliance_revision','actor_revision','peer_revision','occurred_epoch'] as $key) {
                if (!is_int($e[$key]??null)) { throw new \DomainException('Invalid invitation field'); }
            }
            if (min($e['id'],$e['alliance_id'],$e['issuer_id'],$e['recipient_id'],$e['actor_id'],$e['invitation_id'])<=0 || $e['round_id']!==$round || $e['issuer_id']===$e['recipient_id'] || $e['revision']!==$rev || min($e['round_revision'],$e['alliance_revision'],$e['actor_revision'],$e['peer_revision'])<0 || $e['occurred_epoch']<$last || $e['occurred_epoch']>=$end || !is_string($e['request_id']??null) || !AlliancePolicy::validRequest($e['request_id']) || !array_key_exists('join_event_id',$e)) { throw new \DomainException('Invalid invitation scope'); }
            $action=$e['action']??null;
            if ($rev===0) {
                if ($action!=='issue' || $e['id']!==$e['invitation_id'] || $e['actor_id']!==$e['issuer_id'] || $e['join_event_id']!==null) { throw new \DomainException('Invalid invitation root'); }
                $root=$e;
            } else {
                foreach (['invitation_id','alliance_id','issuer_id','recipient_id'] as $key) { if ($e[$key]!==$root[$key]) { throw new \DomainException('Invitation identity changed'); } }
                $issuerRev=$action==='cancel'?$e['actor_revision']:$e['peer_revision'];$recipientRev=$action==='cancel'?$e['peer_revision']:$e['actor_revision'];
                if (!is_string($action) || !self::allowed($action,$e['actor_id'],$root['issuer_id'],$root['recipient_id'],'issue',1,false) || $e['id']===$root['id'] || $e['request_id']===$root['request_id'] || $e['round_revision']<$root['round_revision'] || $e['alliance_revision']<$root['alliance_revision'] || $issuerRev<$root['actor_revision'] || $recipientRev<$root['peer_revision'] || ($action==='accept' ? (!is_int($e['join_event_id']) || $e['join_event_id']<=0 || $e['alliance_revision']===PHP_INT_MAX) : $e['join_event_id']!==null)) { throw new \DomainException('Invalid invitation resolution'); }
                $join=$e['join_event_id'];
            }
            $last=$e['occurred_epoch'];$status=$action;
        }
        return ['round_id'=>$round,'invitation_id'=>$root['id'],'alliance_id'=>$root['alliance_id'],'issuer_id'=>$root['issuer_id'],'recipient_id'=>$root['recipient_id'],'revision'=>count($events)-1,'status'=>$status,'join_event_id'=>$join,'gameplay_allowed'=>false];
    }
    public static function view(int $round,int $viewer,array $events,int $start,int $end): ?array
    {
        $s=self::replay($round,$events,$start,$end);
        return in_array($viewer,[$s['issuer_id'],$s['recipient_id']],true)?$s:null;
    }
}
