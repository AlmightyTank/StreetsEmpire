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
}
