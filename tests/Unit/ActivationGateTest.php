<?php
declare(strict_types=1);
namespace Tests\Unit;
use App\Domain\Rules\ActivationGate;
use PHPUnit\Framework\TestCase;
final class ActivationGateTest extends TestCase
{
    public function test_research_manifest_cannot_activate(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../../rules/reference/pw5-july-2001.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse((new ActivationGate())->allowsLiveRound($manifest));
    }
    public function test_forged_approval_cannot_activate(): void
    {
        self::assertFalse((new ActivationGate())->allowsLiveRound(['live_activation'=>true, 'unresolved'=>[]]));
    }
    public function test_live_rules_need_exact_shape_and_approval_outside_development(): void
    {
        $gate = new ActivationGate();
        $rules = json_decode(file_get_contents(__DIR__.'/../../rules/live/SE-LIVE-0001.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertTrue($gate->allowsLiveRound($rules, 'local'));
        self::assertFalse($gate->allowsLiveRound($rules, 'production'));
        self::assertFalse($gate->allowsLiveRound($rules));
        self::assertTrue($gate->allowsLiveRound(['status'=>'approved'] + $rules, 'production'));
        $bad = [
            ['kind'=>'synthetic'], ['kind'=>'reference'], ['targetEdition'=>'synthetic-only'], ['revision'=>'SE-SYNTHETIC-SALE-01'],
            ['status'=>'draft'], ['surprise'=>1], ['ordinaryTurns'=>['grant'=>2,'intervalSeconds'=>0,'cap'=>200]],
            ['ordinaryTurns'=>['grant'=>2.5,'intervalSeconds'=>600,'cap'=>200]],
            ['initial'=>['cashCents'=>-1] + $rules['initial']], ['initial'=>['turns'=>201] + $rules['initial']],
            ['initial'=>['stock'=>['RES-003'=>-1] + $rules['initial']['stock']] + $rules['initial']],
            ['initial'=>['stock'=>['RES-999'=>1] + $rules['initial']['stock']] + $rules['initial']],
        ];
        foreach ($bad as $i => $change) { self::assertFalse($gate->allowsLiveRound($change + $rules, 'local'), "case $i"); }
    }
}
