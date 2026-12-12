<?php
declare(strict_types=1);
namespace App\Domain\Alliance;

final class LifecyclePolicy
{
    public static function lifecycle(string $state,int $now,int $start,int $end): string
    {
        if ($start<0 || $end<=$start || $end>AlliancePolicy::MAX_EPOCH || $now<0 || $now>AlliancePolicy::MAX_EPOCH) { throw new \DomainException('Invalid lifecycle clock'); }
        return match($state) {
            'ARCHIVED'=>'archived',
            'ACTIVE'=>$now>=$start && $now<$end?'active':'closed',
            'CLOSING','FINALIZED'=>'closed',
            default=>throw new \DomainException('Invalid alliance round lifecycle'),
        };
    }

    /** Internal full replay; only personal intervals may leave the adapter. */
    public static function reconcile(int $round,int $start,int $end,array $events,array $invitations,array $administration,array $visibility): array
    {
        $state=AlliancePolicy::reconcileRound($round,$events,$start,$end);
        $byId=[];$byRevision=[];$open=[];$intervals=[];$joins=[];$removals=[];
        foreach ($events as $e) {
            $byId[$e['id']]=$e;$byRevision[$e['alliance_id']][$e['revision']]=$e;
            $actor=$e['empire_id'];
            if (in_array($e['kind'],['fixture_create','fixture_join'],true)) {
                $open[$actor]=$e['id'];
                $intervals[$e['id']]=['interval_id'=>$e['id'],'round_id'=>$round,'alliance_id'=>$e['alliance_id'],'empire_id'=>$actor,
                    'joined_revision'=>$e['revision'],'joined_epoch'=>$e['occurred_epoch'],'admission_kind'=>$e['kind'],
                    'departure_event_id'=>null,'departed_revision'=>null,'departed_epoch'=>null,'departure_kind'=>null,'invitation_id'=>null,'administration_id'=>null];
            } else {
                $id=$open[$actor];unset($open[$actor]);
                $intervals[$id]=array_replace($intervals[$id],['departure_event_id'=>$e['id'],'departed_revision'=>$e['revision'],'departed_epoch'=>$e['occurred_epoch'],'departure_kind'=>$e['kind']]);
                if ($e['kind']==='fixture_remove') { $removals[$e['id']]=$id; }
            }
        }
        $streams=[];$seen=[];$requests=[];
        foreach ($invitations as $e) {
            if (!is_array($e) || !is_int($e['id']??null) || !is_int($e['invitation_id']??null) || !is_string($e['request_id']??null) || isset($seen[$e['id']]) || isset($requests[$e['request_id']])) { throw new \DomainException('Duplicate or malformed invitation'); }
            $seen[$e['id']]=true;$requests[$e['request_id']]=true;$streams[$e['invitation_id']][]=$e;
        }
        $pending=[];
        foreach ($streams as $id=>$stream) {
            $s=InvitationPolicy::replay($round,$stream,$start,$end);
            if ($id!==$s['invitation_id'] || ($state['alliances'][$s['alliance_id']]['founder_empire_id']??null)!==$s['issuer_id']) { throw new \DomainException('Invitation founder mismatch'); }
            foreach ($stream as $e) {
                $ref=$byRevision[$e['alliance_id']][$e['alliance_revision']]??null;
                if (!$ref || $ref['occurred_epoch']>$e['occurred_epoch']) { throw new \DomainException('Invitation revision missing'); }
            }
            if ($s['status']==='issue') {
                $key=$s['alliance_id'].':'.$s['recipient_id'];
                if (isset($pending[$key])) { throw new \DomainException('Duplicate pending invitation'); }
                $pending[$key]=$id;
            }
            if ($s['status']==='accept') {
                $j=$byId[$s['join_event_id']]??null;$last=$stream[1];
                if (!$j || $j['kind']!=='fixture_join' || $j['alliance_id']!==$s['alliance_id'] || $j['empire_id']!==$s['recipient_id']
                    || $j['revision']!==$last['alliance_revision']+1 || $j['round_revision']!==$last['round_revision'] || $j['empire_revision']!==$last['actor_revision']
                    || $j['occurred_epoch']<$last['occurred_epoch'] || !in_array($j['request_id'],['invite-accept-'.$last['id'],'invite-accept-event-'.$last['id']],true)
                    || isset($joins[$j['id']])) { throw new \DomainException('Invitation settlement mismatch'); }
                $joins[$j['id']]=true;$intervals[$j['id']]['invitation_id']=$id;
            }
        }
        $adminIds=[];$adminRequests=[];
        foreach ($administration as $a) {
            if (!is_array($a) || !is_int($a['id']??null) || !is_string($a['request_id']??null) || !is_int($a['removal_event_id']??null) || !is_int($a['joined_event_id']??null)
                || !is_int($a['alliance_id']??null) || isset($adminIds[$a['id']]) || isset($adminRequests[$a['request_id']])) { throw new \DomainException('Malformed administration'); }
            $id=$removals[$a['removal_event_id']]??null;
            if ($id===null || $id!==$a['joined_event_id'] || $intervals[$id]['administration_id']!==null) { throw new \DomainException('Orphan administration'); }
            AdministrationPolicy::project($round,$a['actor_id'],$state['alliances'][$a['alliance_id']]['founder_empire_id']??0,$a,$byId[$id],$byId[$a['removal_event_id']],$start,$end);
            $intervals[$id]['administration_id']=$a['id'];$adminIds[$a['id']]=true;$adminRequests[$a['request_id']]=true;
        }
        foreach ($intervals as $i) {
            if (($i['departure_kind']==='fixture_remove')!==($i['administration_id']!==null)) { throw new \DomainException('Missing removal receipt'); }
            if (preg_match('/\Ainvite-accept-(?:event-)?[0-9]+\z/D',$byId[$i['interval_id']]['request_id'])===1 && $i['invitation_id']===null) { throw new \DomainException('Missing admission receipt'); }
        }
        $relationships=[];$active=[];$tails=[];$visIds=[];$visRequests=[];
        foreach ($visibility as $e) {
            if (!is_array($e)) { throw new \DomainException('Malformed visibility event'); }
            foreach (['id','round_id','alliance_id','actor_id','actor_joined_event_id','stream_revision','round_revision','alliance_revision','actor_revision','occurred_epoch'] as $k) {
                if (!is_int($e[$k]??null)) { throw new \DomainException('Malformed visibility field'); }
            }
            $aid=$e['alliance_id'];$j=$intervals[$e['actor_joined_event_id']]??null;$ref=$byRevision[$aid][$e['alliance_revision']]??null;$tail=$tails[$aid]??null;
            if ($e['round_id']!==$round || $e['id']<=0 || min($e['actor_revision'],$e['round_revision'])<0 || !$j || !$ref || $j['alliance_id']!==$aid || $j['empire_id']!==$e['actor_id']
                || $j['joined_revision']>$e['alliance_revision'] || ($j['departed_revision']!==null && $j['departed_revision']<=$e['alliance_revision'])
                || $ref['occurred_epoch']>$e['occurred_epoch'] || $e['occurred_epoch']<$start || $e['occurred_epoch']>=$end
                || $e['stream_revision']!==($tail===null?0:$tail['stream_revision']+1) || ($tail && ($tail['occurred_epoch']>$e['occurred_epoch'] || $tail['alliance_revision']>$e['alliance_revision'] || $tail['round_revision']>$e['round_revision']))
                || isset($visIds[$e['id']]) || !is_string($e['request_id']??null) || !AlliancePolicy::validRequest($e['request_id']) || isset($visRequests[$e['request_id']])) { throw new \DomainException('Visibility history mismatch'); }
            $role=AdministrationPolicy::role($e['actor_id'],$state['alliances'][$aid]['founder_empire_id'],true);
            $action=$e['action']??'';
            if (!VisibilityPolicy::allows($action,$role) || !in_array($action,['message_send','enemy_add','enemy_remove'],true)) { throw new \DomainException('Invalid historical authority'); }
            if ($action==='message_send') {
                if (!is_string($e['body']??null) || !VisibilityPolicy::message($e['body']) || ($e['target_id']??null)!==null || ($e['relationship_id']??null)!==null || ($e['relationship_revision']??null)!==null) { throw new \DomainException('Malformed message'); }
            } else {
                if (!is_int($e['relationship_id']??null) || !is_int($e['target_id']??null) || ($e['body']??null)!==null) { throw new \DomainException('Malformed relationship'); }
                $key=$aid.':'.$e['target_id'];$rid=$e['relationship_id'];
                if ($action==='enemy_add') {
                    if (isset($active[$key])) { throw new \DomainException('Duplicate relationship'); }
                    foreach ($intervals as $target) {
                        if ($target['alliance_id']===$aid && $target['empire_id']===$e['target_id'] && $target['joined_revision']<=$e['alliance_revision'] && ($target['departed_revision']===null || $target['departed_revision']>$e['alliance_revision'])) { throw new \DomainException('Historical enemy target was a member'); }
                    }
                    $active[$key]=$rid;
                } else {
                    if (($active[$key]??null)!==$rid) { throw new \DomainException('Orphan relationship closure'); }
                    unset($active[$key]);
                }
                $relationships[$rid][]=$e;
                VisibilityPolicy::replay($round,$aid,$relationships[$rid],$start,$end);
            }
            $tails[$aid]=$e;$visIds[$e['id']]=true;$visRequests[$e['request_id']]=true;
        }
        ksort($intervals,SORT_REGULAR);ksort($pending);ksort($active);
        return ['intervals'=>$intervals,'active_memberships'=>$state['active_memberships'],'pending'=>$pending,'enemies'=>$active,'alliances'=>$state['alliances'],'gameplay_allowed'=>false];
    }

    public static function personalPage(array $intervals,int $viewer,int $after,int $limit): ?array
    {
        if ($viewer<=0 || !VisibilityPolicy::page($after,$limit)) { return null; }
        $items=[];$more=false;
        foreach ($intervals as $id=>$i) {
            if ($id<=$after || $i['empire_id']!==$viewer) { continue; }
            if (count($items)===$limit) { $more=true;break; }
            $items[]=$i;
        }
        return ['items'=>$items,'next_after'=>$more?end($items)['interval_id']:null,'gameplay_allowed'=>false];
    }
}
