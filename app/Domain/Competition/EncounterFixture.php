<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Rules\CanonicalJson;
use App\Domain\Store\SaleFixture;

final class EncounterFixture
{
    public const REVISION='SE-SYNTHETIC-ENCOUNTER-01';
    public static function manifest(): \stdClass
    {
        return (object)['schemaVersion'=>1,'revision'=>self::REVISION,'kind'=>'synthetic','targetEdition'=>'synthetic-only',
            'live_activation'=>false,'roundEligible'=>false,'settlementEnabled'=>false,
            'economyRevision'=>SaleFixture::REVISION,'economyHash'=>CanonicalJson::hash(SaleFixture::manifest()),
            'rc1Blob'=>'1ad13996f49ccd00ba022d5413a4aa716a9671c3','specBlob'=>'381ae3b64f1bb50b0e33e83ab027a3e221954f9d',
            'categories'=>(object)EncounterPolicy::CATEGORIES,'turnCostReference'=>EncounterPolicy::COST,'skirmishMinimumVehicles'=>1,
            'counterResetApproxSeconds'=>[600,1200], 'counterWindow'=>null,'counterLimit'=>null,
            'range'=>null,'protection'=>null,'equipmentEffectiveness'=>null,'allocation'=>null,'vehicleParticipation'=>null,
            'outcome'=>null,'losses'=>null,'rewards'=>null,'support'=>null,'failedCharge'=>null,'historicalOrdering'=>null,
            'testOnly'=>'record current persisted eligibility snapshot; no accrual, debit, outcomes or counters; range and protection unresolved; not playable'];
    }
    public static function hash(): string { return CanonicalJson::hash(self::manifest()); }
}
