<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** Synthetic policies only; never a July eligibility or overflow default. */
final class RewardPolicy
{
    public const INACTIVITY_SECONDS=21600;
    public const INACTIVITY_TURNS=6;
    public const POLL_TURNS=5;
    public const CAP=200;
    public const MAX_EPOCH=253402300799;

    public static function inactive(?int $previous,int $login,int $now,int $start,int $end): bool
    {
        return $previous!==null && $previous>=0 && $start>=0 && $start<$end && $end<=self::MAX_EPOCH
            && $login>=$start && $login<$end && $now>=$login && $now<$end
            && $previous<=$login && $login-$previous>=self::INACTIVITY_SECONDS;
    }

    public static function grant(int $balance,string $kind): array
    {
        if ($balance<0 || $balance>self::CAP) { throw new \DomainException('Unsupported reward balance.'); }
        $nominal=match($kind) {'inactivity'=>self::INACTIVITY_TURNS,'poll'=>self::POLL_TURNS,default=>throw new \DomainException('Unknown reward.')};
        $granted=min(self::CAP-$balance,$nominal);
        return ['nominal'=>$nominal,'granted'=>$granted,'discarded'=>$nominal-$granted,'balance'=>$balance+$granted];
    }

    public static function validPayout(int $percent): bool { return $percent>=1 && $percent<=99; }
    public static function validChoice(string $choice): bool { return in_array($choice,['A','B'],true); }
    public static function validRequest(string $request): bool { return preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/D',$request)===1; }

    /** RC1 arithmetic candidate only; does not credit income or establish fair-pay policy. */
    public static function split(int $gross,int $percent): array
    {
        if ($gross<0 || !self::validPayout($percent)) { throw new \DomainException('Invalid payout.'); }
        $share=intdiv($gross,100)*$percent+intdiv(($gross%100)*$percent,100);
        return ['crew'=>$share,'retained'=>$gross-$share];
    }
}
