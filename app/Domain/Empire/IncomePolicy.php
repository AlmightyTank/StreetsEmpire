<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** RC1 candidate only. No passive income or live settlement. */
final class IncomePolicy
{
    public const RATE_CENTS=250;

    public static function settle(int $cash,int $crew,int $turns,int $payout): array
    {
        if ($turns<1 || $turns>OrdinaryTurns::CAP || !RewardPolicy::validPayout($payout)) {
            throw new \DomainException('Invalid income inputs.');
        }
        $gross=CheckedAmount::multiply(CheckedAmount::multiply($crew,$turns),self::RATE_CENTS);
        $split=RewardPolicy::split($gross,$payout);
        return ['gross'=>$gross,'crew_share'=>$split['crew'],'retained'=>$split['retained'],'cash'=>CheckedAmount::add($cash,$split['retained'])];
    }
}
