<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class RetentionPolicy
{
    public const THRESHOLD=70;
    public const MAX_BP=500;
    public const CHECKPOINT_SECONDS=43200;

    public static function slot(int $start,int $end,int $now): int
    {
        if ($start<0 || $start>=$end || $end>253402300799 || $now<$start || $now>=$end) { throw new \DomainException('Checkpoint outside round.'); }
        return intdiv($now-$start,self::CHECKPOINT_SECONDS);
    }

    public static function departures(int $population,int $morale): int
    {
        if ($population<0 || $morale<0 || $morale>100) { throw new \DomainException('Invalid retention inputs.'); }
        // floor(N * 500 * max(0,70-H) / 700000), reduced to N*gap/1400.
        $gap=max(0,self::THRESHOLD-$morale);
        return intdiv($population,1400)*$gap+intdiv(($population%1400)*$gap,1400);
    }

    public static function recoveryAllowed(?string $policy): bool
    {
        // No approved recovery effects or fair-pay policy in this revision.
        return false;
    }

    public static function settle(array $stock,int $payout,int $crewMorale,int $enforcerMorale): array
    {
        $c=$stock['RES-003']; $e=$stock['RES-004'];
        $dc=self::departures($c,$crewMorale); $de=self::departures($e,$enforcerMorale);
        // Recompute coverage with no resource flow or medicine use.
        $stock['RES-003']=$c-$dc; $stock['RES-004']=$e-$de;
        $scores=ConsumptionPolicy::coverageScores($stock,$payout);
        return ['crew_before'=>$c,'enforcers_before'=>$e,'crew_departed'=>$dc,'enforcers_departed'=>$de,
            'crew_after'=>$c-$dc,'enforcers_after'=>$e-$de,'crew_morale_before'=>$crewMorale,'enforcer_morale_before'=>$enforcerMorale,
            'crew_morale_after'=>$scores['crew_after'],'enforcer_morale_after'=>$scores['enforcer_after'],'scores'=>$scores['scores']];
    }
}
