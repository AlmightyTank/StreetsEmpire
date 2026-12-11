<?php
declare(strict_types=1);
namespace App\Domain\Competition;

/** Bounded candidate projections, never a ranking or settlement authorization. */
final class OpponentPolicy
{
    public const MAX_PAGE=25;

    public static function validPage(int $after,int $limit): bool
    {
        return $after>=0 && $limit>=1 && $limit<=self::MAX_PAGE;
    }

    /** Rows are already same-round, distinct active candidates, ordered by empire ID. */
    public static function page(array $rows,int $after,int $limit): array
    {
        if (!self::validPage($after,$limit) || !array_is_list($rows) || count($rows)>$limit+1) {
            throw new \DomainException('Invalid opponent page.');
        }
        $items=[];$last=$after;
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['id']??null) || !is_int($row['revision']??null) || $row['id']<=$last || $row['revision']<0) {
                throw new \DomainException('Invalid opponent ordering or identity.');
            }
            $last=$row['id'];
            $items[]=['empire_id'=>$row['id'],'revision'=>$row['revision']];
        }
        $more=count($items)>$limit;
        if ($more) { array_pop($items); }
        return ['items'=>$items,'next_after'=>$more?$items[count($items)-1]['empire_id']:null,'settlement_allowed'=>false];
    }

    /** Shared preflight predicate, including monotonic event time. */
    public static function preflight(int $round,string $state,int $start,int $end,int $now,?int $latest,array $actor,array $target,string $category,string $request,int $actorRevision,int $targetRevision,int $vehicles): bool
    {
        return $latest!==null && $latest>=$start && $latest<=$now
            && EncounterPolicy::eligible($round,$state,$start,$end,$now,$actor,$target,$category,$request,$actorRevision,$targetRevision,$vehicles);
    }
}
