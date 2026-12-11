<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class ConsumptionFixture
{
    public const REVISION='SE-SYNTHETIC-CONSUMPTION-01';
    public static function manifest(): \stdClass
    {
        $m=ProductionFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'RC1 provisional morale and resource flow; synthetic only'];
        $m->scouting->upkeepEnabled=true;
        $m->consumption=(object)[
            'rateHundredths'=>10,'resourcePopulation'=>(object)['RES-005'=>'pre-action crew','RES-006'=>'pre-action crew','RES-007'=>'pre-action enforcers'],
            'carry'=>'per empire and resource; initial zero; no shortage debt',
            'coverage'=>'post-action population and post-consumption stock',
            'supplyReservePerCrew'=>10,'goodsReservePerCrew'=>1,'beverageReservePerEnforcer'=>1,'equipmentReservePerEnforcer'=>1,
            'referencePayout'=>35,'crewMorale'=>'minimum of compensation/supplies/goods coverage',
            'enforcerMorale'=>'clamp(100 - missing beverages - missing equipment,0,100)',
            'equipment'=>'sum of tiers; test-only; no consumption',
            'order'=>'ordinary accrual, action income/recruitment or production, consumption, morale; one atomic transaction',
            'checkpoint'=>'after scout or produce only; payout preference takes effect at next economic action',
            'fairPayPolicy'=>null,'medicinePolicy'=>null,'historicalEquipmentCoverage'=>null,'historicalActionOrder'=>null,
        ];
        return $m;
    }
}
