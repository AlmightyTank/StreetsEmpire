<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class OrdinaryTurns
{
    public const CAP = 200;
    public const INTERVAL = 600;
    public const GRANT = 2;
    public const MAX_EPOCH = 253402300799;

    /** Ordinary balances only; never clip a bonus or starting-over-cap balance. */
    public static function reconcile(int $balance, int $boundary, int $now,
        int $perInterval = self::GRANT, int $interval = self::INTERVAL, int $cap = self::CAP): array
    {
        if ($balance < 0 || $balance > $cap || $perInterval < 1 || $interval < 1 || $boundary < 0 || $now < 0
            || $boundary > self::MAX_EPOCH || $now > self::MAX_EPOCH) {
            throw new \DomainException('Unsupported turn state.');
        }
        $intervals = intdiv(max(0, $now - $boundary), $interval);
        $earned = CheckedAmount::multiply($intervals, $perInterval);
        $grant = min($cap - $balance, $earned);
        return [
            'balance'=>CheckedAmount::add($balance, $grant),
            'boundary'=>CheckedAmount::add($boundary, CheckedAmount::multiply($intervals, $interval)),
            'intervals'=>$intervals, 'granted'=>$grant, 'discarded'=>$earned-$grant,
        ];
    }

    /** Where a new empire's turn clock begins: the round start, or the latest tick for someone joining late. */
    public static function boundary(int $start, int $now, int $interval): int
    {
        if ($start < 0 || $now < 0 || $interval < 1) { throw new \DomainException('Unsupported turn state.'); }
        return $start + intdiv(max(0, $now - $start), $interval) * $interval;
    }
}
