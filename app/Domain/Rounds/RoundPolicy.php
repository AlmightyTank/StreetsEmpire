<?php
declare(strict_types=1);
namespace App\Domain\Rounds;

final class RoundPolicy
{
    public const STATES = ['SCHEDULED','REGISTRATION','ACTIVE','CLOSING','FINALIZED','ARCHIVED'];
    public const MAX_EPOCH = 253402300799;

    public static function validSchedule(int $opens, int $closes, int $starts, int $ends, int $capacity): bool
    {
        return $opens >= 0 && $opens < $closes && $closes <= $starts && $starts < $ends
            && $ends <= self::MAX_EPOCH && $capacity >= 1 && $capacity <= 2147483647;
    }

    public static function canReserve(string $state, int $now, int $opens, int $closes, int $count, int $capacity): bool
    {
        return $state === 'REGISTRATION' && $now >= $opens && $now < $closes && $count >= 0 && $count < $capacity;
    }

    /** Live rounds may accept players until they end. */
    public static function validLiveSchedule(int $opens, int $closes, int $starts, int $ends, int $capacity): bool
    {
        return $opens >= 0 && $opens < $starts && $opens < $closes && $closes <= $ends && $starts < $ends
            && $ends <= self::MAX_EPOCH && $capacity >= 1 && $capacity <= 2147483647;
    }

    public static function canJoin(string $state, int $now, int $opens, int $closes): bool
    {
        return in_array($state, ['REGISTRATION','ACTIVE'], true) && $now >= $opens && $now < $closes;
    }

    public static function next(string $state, int $now, int $opens, int $starts, int $ends, bool $finalSnapshotVerified): ?string
    {
        return match ($state) {
            'SCHEDULED' => $now >= $opens && $now < $ends ? 'REGISTRATION' : null,
            'REGISTRATION' => $now >= $starts && $now < $ends ? 'ACTIVE' : null,
            'ACTIVE' => $now >= $ends ? 'CLOSING' : null,
            'CLOSING' => $now >= $ends && $finalSnapshotVerified ? 'FINALIZED' : null,
            'FINALIZED' => $now >= $ends && $finalSnapshotVerified ? 'ARCHIVED' : null,
            default => null,
        };
    }

    public static function actionWindow(string $state, int $now, int $starts, int $ends): bool
    {
        return $state === 'ACTIVE' && $now >= $starts && $now < $ends;
    }
}
