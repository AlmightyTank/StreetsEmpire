<?php
declare(strict_types=1);
namespace App\Domain\Alliance;

/** Synthetic event replay only; never historical command authorization. */
final class AlliancePolicy
{
    public const CAP=20;
    public const MAX_EPOCH=253402300799;
    public const KINDS=['fixture_create','fixture_join','fixture_leave','fixture_remove'];

    public static function validRequest(string $request): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D',$request)===1;
    }

    public static function nextRevision(string $kind,?int $alliance,?int $expected): ?int
    {
        if ($kind==='fixture_create') { return $alliance===null && $expected===null ? 0 : null; }
        return in_array($kind,self::KINDS,true) && $alliance!==null && $alliance>0 && $expected!==null && $expected>=0 && $expected<PHP_INT_MAX ? $expected+1 : null;
    }

    private static function scope(int $round,int $start,int $end,array $events): void
    {
        if ($round<=0 || $start<0 || $start>=$end || $end>self::MAX_EPOCH || !array_is_list($events)) {
            throw new \DomainException('Invalid alliance stream');
        }
    }

    private static function event(mixed $e,int $round,int $start,int $end): void
    {
        if (!is_array($e)) { throw new \DomainException('Invalid event'); }
        foreach (['id','round_id','alliance_id','revision','round_sequence','round_revision','empire_id','empire_revision','occurred_epoch'] as $key) {
            if (!is_int($e[$key]??null)) { throw new \DomainException('Invalid event field'); }
        }
        if (min($e['id'],$e['alliance_id'],$e['empire_id'])<=0 || $e['round_id']!==$round
            || min($e['revision'],$e['round_sequence'],$e['round_revision'],$e['empire_revision'])<0
            || $e['occurred_epoch']<$start || $e['occurred_epoch']>=$end
            || !in_array($e['kind']??null,self::KINDS,true) || !is_string($e['request_id']??null) || !self::validRequest($e['request_id'])) {
            throw new \DomainException('Invalid event scope');
        }
    }

    public static function replay(int $round,int $alliance,array $events,int $start,int $end): array
    {
        self::scope($round,$start,$end,$events);
        if ($alliance<=0 || !$events) { throw new \DomainException('Missing alliance'); }
        $members=[];$founder=null;$last=$start;$seq=-1;$roundRev=-1;$ids=[];$requests=[];$empireRevs=[];
        foreach ($events as $revision=>$e) {
            self::event($e,$round,$start,$end);
            $id=$e['empire_id'];$kind=$e['kind'];
            if (isset($ids[$e['id']]) || isset($requests[$e['request_id']]) || $e['alliance_id']!==$alliance || $e['revision']!==$revision
                || $e['occurred_epoch']<$last || $e['round_sequence']<=$seq || $e['round_revision']<$roundRev || $e['empire_revision']<($empireRevs[$id]??0)) {
                throw new \DomainException('Invalid event order or identity');
            }
            if ($revision===0 && $kind==='fixture_create' && $e['id']===$alliance) {
                $founder=$id;$members[$id]=true;
            } elseif ($revision>0 && $kind==='fixture_join' && !isset($members[$id]) && count($members)<self::CAP) {
                $members[$id]=true;
            } elseif ($revision>0 && in_array($kind,['fixture_leave','fixture_remove'],true) && $id!==$founder && isset($members[$id])) {
                unset($members[$id]);
            } else { throw new \DomainException('Invalid synthetic transition'); }
            $ids[$e['id']]=true;$requests[$e['request_id']]=true;$empireRevs[$id]=$e['empire_revision'];
            $last=$e['occurred_epoch'];$seq=$e['round_sequence'];$roundRev=$e['round_revision'];
        }
        $roster=array_keys($members);sort($roster,SORT_REGULAR);
        return ['round_id'=>$round,'alliance_id'=>$alliance,'founder_empire_id'=>$founder,'revision'=>count($events)-1,'members'=>$roster,'gameplay_allowed'=>false];
    }

    /** Full round replay validates the proposed one-membership safety invariant across streams. */
    public static function reconcileRound(int $round,array $events,int $start,int $end): array
    {
        self::scope($round,$start,$end,$events);
        $streams=[];$active=[];$last=$start;$roundRev=-1;$ids=[];$requests=[];$empireRevs=[];
        foreach ($events as $seq=>$e) {
            self::event($e,$round,$start,$end);
            $id=$e['empire_id'];$alliance=$e['alliance_id'];
            if ($e['round_sequence']!==$seq || isset($ids[$e['id']]) || isset($requests[$e['request_id']]) || $e['occurred_epoch']<$last
                || $e['round_revision']<$roundRev || $e['empire_revision']<($empireRevs[$id]??0)) {
                throw new \DomainException('Invalid round sequence');
            }
            if (in_array($e['kind'],['fixture_leave','fixture_remove'],true)) {
                if (($active[$id]??null)!==$alliance) { throw new \DomainException('Membership scope mismatch'); }
                unset($active[$id]);
            } else {
                if (isset($active[$id])) { throw new \DomainException('Duplicate active membership'); }
                $active[$id]=$alliance;
            }
            $streams[$alliance][]=$e;$ids[$e['id']]=true;$requests[$e['request_id']]=true;$empireRevs[$id]=$e['empire_revision'];
            $last=$e['occurred_epoch'];$roundRev=$e['round_revision'];
        }
        $states=[];foreach ($streams as $id=>$stream) { $states[$id]=self::replay($round,$id,$stream,$start,$end); }
        ksort($states,SORT_REGULAR);ksort($active,SORT_REGULAR);
        return ['alliances'=>$states,'active_memberships'=>$active,'gameplay_allowed'=>false];
    }

    public static function memberView(int $round,int $alliance,int $viewer,array $events,int $start,int $end): ?array
    {
        $state=self::replay($round,$alliance,$events,$start,$end);
        return $viewer>0 && in_array($viewer,$state['members'],true) ? $state : null;
    }
}
