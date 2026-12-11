<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class RetentionFixture
{
    public const REVISION='SE-SYNTHETIC-RETENTION-01';

    public static function manifest(): \stdClass
    {
        $m=ConsumptionFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'RC1 voluntary turnover candidate; synthetic only'];
        $m->retention=(object)['threshold'=>70,'maxBasisPoints'=>500,'checkpointSeconds'=>43200,
            'checkpoint'=>'explicit once per round-relative 12-hour slot after a completed economic action in that slot; no catch-up',
            'formula'=>'floor(N*500*max(0,70-H)/700000)','moraleInput'=>'persisted last settlement morale',
            'moraleOutput'=>'recompute coverage after departure without consumption',
            'historicalTiming'=>null,'fairPayPolicy'=>null,'medicineEffect'=>null,'recoveryEnabled'=>false];
        return $m;
    }
}
