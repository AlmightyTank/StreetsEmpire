<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class ProductionPolicy
{
    public const RATE_HUNDREDTHS=100;

    public static function settle(int $balance,int $goods,int $enforcers,int $morale,int $turns): array
    {
        if ($balance>OrdinaryTurns::CAP || $enforcers<0 || $morale<0 || $morale>100 || $turns<1 || $turns>OrdinaryTurns::CAP) { throw new \DomainException('Invalid production inputs.'); }
        $remaining=CheckedAmount::subtract($balance,$turns);
        // floor(E*T*H/100), without overflowing a representable final result.
        $factor=$turns*$morale;
        $produced=CheckedAmount::add(CheckedAmount::multiply(intdiv($enforcers,100),$factor),intdiv(($enforcers%100)*$factor,100));
        return ['turns'=>$remaining,'produced'=>$produced,'goods'=>CheckedAmount::add($goods,$produced)];
    }
}
