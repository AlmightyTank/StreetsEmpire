<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** RC1 synthetic resource flow and coverage; never a live fair-pay policy. */
final class ConsumptionPolicy
{
    public const RESOURCES=['RES-005','RES-006','RES-007'];
    public const RATE=10;
    public const REFERENCE_PAYOUT=35;

    public static function flow(int $stock,int $population,int $turns,int $carry): array
    {
        if ($stock<0 || $population<0 || $turns<1 || $turns>200 || $carry<0 || $carry>99) { throw new \DomainException('Invalid consumption inputs.'); }
        // Exact hundredths without overflowing a representable demand.
        $tail=($population%10)*$turns*10+$carry;
        $demand=CheckedAmount::add(CheckedAmount::multiply(intdiv($population,10),$turns),intdiv($tail,100));
        $used=min($stock,$demand);
        return ['stock_before'=>$stock,'stock_after'=>$stock-$used,'demand'=>$demand,'used'=>$used,'shortage'=>$demand-$used,'carry_before'=>$carry,'carry_after'=>$tail%100];
    }

    /** min(100,floor(stock*factor/population)), no unsafe multiplication. */
    public static function coverage(int $stock,int $population,int $factor=100): int
    {
        if ($stock<0 || $population<0 || !in_array($factor,[10,100],true)) { throw new \DomainException('Invalid coverage inputs.'); }
        if ($population===0) { return 100; }
        $whole=intdiv($stock,$population);
        if ($whole>=intdiv(100,$factor)) { return 100; }
        $part=$stock%$population; $rem=0; $score=$whole*$factor;
        for ($i=0;$i<$factor;$i++) {
            if ($rem >= $population-$part) { ++$score; $rem-=$population-$part; }
            else { $rem+=$part; }
        }
        return min(100,$score);
    }

    public static function settle(array $stock,array $carry,int $preCrew,int $preEnforcers,int $turns,int $payout,int $crewBefore,int $enforcerBefore): array
    {
        if (!RewardPolicy::validPayout($payout) || $crewBefore<0 || $crewBefore>100 || $enforcerBefore<0 || $enforcerBefore>100) { throw new \DomainException('Invalid morale inputs.'); }
        $flows=[];
        foreach (self::RESOURCES as $asset) {
            $flows[$asset]=self::flow($stock[$asset],$asset==='RES-007'?$preEnforcers:$preCrew,$turns,$carry[$asset]);
            $stock[$asset]=$flows[$asset]['stock_after'];
        }
        return ['flows'=>$flows,'crew_before'=>$crewBefore,'enforcer_before'=>$enforcerBefore]+self::coverageScores($stock,$payout);
    }

    public static function coverageScores(array $stock,int $payout): array
    {
        if (!RewardPolicy::validPayout($payout)) { throw new \DomainException('Invalid payout.'); }
        $crew=$stock['RES-003']; $enforcers=$stock['RES-004'];
        $equipment=EmpireFixture::equipmentTotal($stock);
        $scores=['compensation'=>self::coverage($payout,self::REFERENCE_PAYOUT),'supplies'=>self::coverage($stock['RES-005'],$crew,10),'goods'=>self::coverage($stock['RES-006'],$crew)];
        $crewAfter=min($scores);
        $enforcerAfter=max(0,100-min(100,max(0,$enforcers-$stock['RES-007']))-min(100,max(0,$enforcers-$equipment)));
        return ['crew_after'=>$crewAfter,'enforcer_after'=>$enforcerAfter,'scores'=>$scores];
    }
}
