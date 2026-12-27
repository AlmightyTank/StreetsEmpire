<?php
declare(strict_types=1);
namespace App\Domain\Rules;

/**
 * Decides whether rules may drive a real round. Research and test-only rules never can.
 * Provisional live rules run on development machines only; anywhere else they must be approved.
 */
final class ActivationGate
{
    public function allowsLiveRound(array $manifest, string $environment = 'production'): bool
    {
        if (($manifest['kind'] ?? null) !== 'live') { return false; }
        $m = json_decode((string) json_encode($manifest));
        return $m instanceof \stdClass && LiveRules::valid($m)
            && ($m->status === 'approved' || in_array($environment, ['local', 'testing'], true));
    }
}
