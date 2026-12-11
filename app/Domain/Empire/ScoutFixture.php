<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class ScoutFixture
{
    public const REVISION='SE-SYNTHETIC-SCOUT-01';
    public static function manifest(): \stdClass
    {
        $m=RewardFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'RC1 provisional recruitment; synthetic scouting only'];
        $m->scouting=(object)['districts'=>(object)ScoutPolicy::DISTRICTS,'crewChancePercent'=>52,'enforcerChancePercent'=>15,'districtModifiers'=>null,'historicalActionOrder'=>null,'syntheticDistrictPolicy'=>'neutral','syntheticOrder'=>'ordinary accrual then spend and recruit atomically','rng'=>'SE-SCOUT-01 SHA256 rejection sampling','incomeEnabled'=>false,'upkeepEnabled'=>false];
        return $m;
    }
}
