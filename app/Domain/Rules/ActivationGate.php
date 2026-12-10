<?php
declare(strict_types=1);
namespace App\Domain\Rules;

/** Foundation-only gate: no manifest can activate a live round until the
 * fidelity audit and an authoritative activation service are implemented. */
final class ActivationGate
{
    public function allowsLiveRound(array $manifest): bool
    {
        return false;
    }
}
