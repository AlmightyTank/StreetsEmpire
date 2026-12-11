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
    public static function reconcile(int $balance, int $boundary, int $now): array
    {
        if ($balance < 0 || $balance > self::CAP || $boundary < 0 || $now < 0
            || $boundary > self::MAX_EPOCH || $now > self::MAX_EPOCH) {
            throw new \DomainException('Unsupported turn state.');
        }
        $intervals = intdiv(max(0, $now - $boundary), self::INTERVAL);
        $earned = CheckedAmount::multiply($intervals, self::GRANT);
        $grant = min(self::CAP - $balance, $earned);
        return [
            'balance'=>CheckedAmount::add($balance, $grant),
            'boundary'=>CheckedAmount::add($boundary, CheckedAmount::multiply($intervals, self::INTERVAL)),
            'intervals'=>$intervals, 'granted'=>$grant, 'discarded'=>$earned-$grant,
        ];
    }
}
