<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class ProductionFixture
{
    public const REVISION='SE-SYNTHETIC-PRODUCTION-01';
    public static function manifest(): \stdClass
    {
        $m=IncomeFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'RC1 provisional production candidate; synthetic only'];
        $m->income->eligibleActions=['scout','produce'];
        $m->production=(object)['rateHundredths'=>ProductionPolicy::RATE_HUNDREDTHS,'population'=>'pre-action enforcers','morale'=>'pre-action enforcer morale','syntheticRounding'=>'floor per action; no carry','historicalRounding'=>null,'historicalModifiers'=>null,'historicalActionOrder'=>null,'syntheticOrder'=>'ordinary accrual then spend, income and production atomically'];
        return $m;
    }
}
