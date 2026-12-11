<?php
declare(strict_types=1);
namespace App\Domain\Competition;

use App\Domain\Rules\CanonicalJson;

final class SkirmishFixture
{
    public const REVISION='SE-SYNTHETIC-SKIRMISH-01';
    public static function manifest(): \stdClass
    {
        return (object)['schemaVersion'=>1,'revision'=>self::REVISION,'kind'=>'synthetic','targetEdition'=>'synthetic-only',
            'live_activation'=>false,'roundEligible'=>false,'historicalSettlementEnabled'=>false,
            'encounterHash'=>EncounterFixture::hash(),'economyHash'=>EncounterFixture::manifest()->economyHash,
            'category'=>'PVP-001','turnCost'=>2,'testOutcome'=>'TEST_NO_EFFECT','testSettlementEnabled'=>true,
            'losses'=>null,'rewards'=>null,'effectiveness'=>null,'allocation'=>null,'range'=>null,'protection'=>null,
            'counterWindow'=>null,'historicalOrdering'=>null,'testOnly'=>'fixed no-effect outcome; actor turn debit only; no combat model'];
    }
    public static function hash(): string { return CanonicalJson::hash(self::manifest()); }
}
