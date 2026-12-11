<?php
declare(strict_types=1);
namespace App\Domain\Empire;

final class CheckedAmount
{
    public static function add(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) { throw new \DomainException('Invalid or overflowing amount.'); }
        return $a + $b;
    }

    public static function subtract(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $b > $a) { throw new \DomainException('Insufficient or invalid amount.'); }
        return $a - $b;
    }

    public static function multiply(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || ($b !== 0 && $a > intdiv(PHP_INT_MAX, $b))) { throw new \DomainException('Invalid or overflowing product.'); }
        return $a * $b;
    }

    public static function transfer(int $from, int $to, int $amount): array
    {
        if ($amount <= 0) { throw new \DomainException('Positive transfer required.'); }
        return [self::subtract($from, $amount), self::add($to, $amount)];
    }
}
