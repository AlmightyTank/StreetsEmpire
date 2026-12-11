<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** Frozen RC1 partial reference, never a complete net worth or ranking score. */
final class PartialValuation
{
    public const RC1_BLOB='1ad13996f49ccd00ba022d5413a4aa716a9671c3';
    public const UNIT_CENTS=['RES-003'=>200000,'RES-004'=>75000,'RES-005'=>10,'RES-006'=>300,'RES-008'=>500,'RES-009'=>300000];

    public static function project(int $cash,array $stock): array
    {
        $keys=array_keys($stock);sort($keys);$expected=array_keys(EmpireFixture::STOCK);sort($expected);
        if ($cash<0 || $keys!==$expected) { throw new \DomainException('Invalid valuation snapshot.'); }
        $total=$cash;$rows=['RES-001'=>['quantity'=>$cash,'unit_cents'=>1,'value_cents'=>$cash,'status'=>'known']];$unknown=[];
        foreach (EmpireFixture::STOCK as $id=>$unused) {
            $quantity=$stock[$id];
            if (!is_int($quantity) || $quantity<0) { throw new \DomainException('Invalid valuation stock.'); }
            $unit=self::UNIT_CENTS[$id]??null;
            $value=$unit===null?null:CheckedAmount::multiply($quantity,$unit);
            if ($value===null) { $unknown[]=$id; } else { $total=CheckedAmount::add($total,$value); }
            $rows[$id]=['quantity'=>$quantity,'unit_cents'=>$unit,'value_cents'=>$value,'status'=>$unit===null?'unknown':'known'];
        }
        return ['reference_revision'=>'SE-RC1-20261210','reference_git_blob'=>self::RC1_BLOB,'partial_net_worth_cents'=>$total,
            'complete_net_worth_cents'=>null,'is_complete'=>false,'ranking_allowed'=>false,'historical_rounding'=>null,
            'breakdown'=>$rows,'unvalued_resources'=>$unknown,'excluded_resources'=>['RES-002','RES-014']];
    }
}
