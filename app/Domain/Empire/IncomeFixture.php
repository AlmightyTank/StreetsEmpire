<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class IncomeFixture
{
    public const REVISION='SE-SYNTHETIC-INCOME-01';
    public static function manifest(): \stdClass
    {
        $m=ScoutFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'RC1 provisional income candidate; synthetic only'];
        $m->scouting->incomeEnabled=true;
        $m->income=(object)['rateCents'=>IncomePolicy::RATE_CENTS,'population'=>'pre-action crew','payout'=>'floor gross times preference divided by 100','allocation'=>'crew share external allocation; credit retained cash only','eligibleActions'=>['scout'],'cityModifiers'=>null,'allianceDues'=>null,'fairPayPolicy'=>null,'historicalActionOrder'=>null];
        return $m;
    }
}
