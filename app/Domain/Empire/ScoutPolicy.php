<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class ScoutPolicy
{
    public const DISTRICTS=['ACT-001'=>'Casino District','ACT-002'=>'Wino Slums','ACT-003'=>'Low Rent District','ACT-004'=>'Nightclub District','ACT-005'=>'Urban Ghetto'];
    public const CREW_CHANCE=52;
    public const ENFORCER_CHANCE=15;
    public static function valid(string $district,int $turns): bool
    {
        return isset(self::DISTRICTS[$district]) && $turns>=1 && $turns<=OrdinaryTurns::CAP;
    }
    /** Reproducible synthetic RNG; seed supplied only by trusted server/test code. */
    public static function recruit(string $district,int $turns,string $seed): array
    {
        if (!self::valid($district,$turns) || !preg_match('/\A[0-9a-f]{64}\z/D',$seed)) { throw new \DomainException('Invalid scouting fixture.'); }
        $crew=0; $enforcers=0;
        for ($i=0;$i<$turns;$i++) {
            $crew+=(int)(self::roll($seed,2*$i)<self::CREW_CHANCE);
            $enforcers+=(int)(self::roll($seed,2*$i+1)<self::ENFORCER_CHANCE);
        }
        return ['crew'=>$crew,'enforcers'=>$enforcers];
    }
    private static function roll(string $seed,int $index): int
    {
        for ($retry=0;$retry<1024;$retry++) {
            $byte=ord(hash('sha256','SE-SCOUT-01:'.$seed.':'.$index.':'.$retry,true)[0]);
            if ($byte<200) { return $byte%100; }
        }
        throw new \RuntimeException('Random draw retry limit.');
    }
    public static function settle(int $balance,int $crew,int $enforcers,int $turns,array $draw): array
    {
        if ($balance>OrdinaryTurns::CAP || $turns<1 || $turns>OrdinaryTurns::CAP || $draw['crew']<0 || $draw['crew']>$turns || $draw['enforcers']<0 || $draw['enforcers']>$turns) { throw new \DomainException('Invalid scouting settlement.'); }
        return ['turns'=>CheckedAmount::subtract($balance,$turns),'crew'=>CheckedAmount::add($crew,$draw['crew']),'enforcers'=>CheckedAmount::add($enforcers,$draw['enforcers'])];
    }
}
