<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** Ownership and coverage only; no allocation, travel or combat authority. */
final class EquipmentInventory
{
    public const TIERS=['RES-010','RES-011','RES-012','RES-013'];
    public const VEHICLE_CAPACITY=6;

    public static function project(array $stock): array
    {
        $keys=array_keys($stock); sort($keys); $expected=array_keys(EmpireFixture::STOCK); sort($expected);
        if ($keys!==$expected) { throw new \DomainException('Invalid inventory resource set.'); }
        foreach ($stock as $quantity) {
            if (!is_int($quantity) || $quantity<0) { throw new \DomainException('Invalid inventory quantity.'); }
        }
        $tiers=[];
        foreach (self::TIERS as $id) { $tiers[$id]=$stock[$id]; }
        $total=EmpireFixture::equipmentTotal($stock);
        $n=$stock['RES-004']; $vehicles=$stock['RES-009'];
        $overflow=$vehicles>intdiv(PHP_INT_MAX,self::VEHICLE_CAPACITY);
        $capacity=$overflow?null:CheckedAmount::multiply($vehicles,self::VEHICLE_CAPACITY);
        // An overflowing theoretical capacity still exceeds every representable roster.
        $covered=$overflow?$n:min($n,$capacity);
        return ['tiers'=>$tiers,'total_equipment'=>$total,'enforcers'=>$n,
            'equipment_covered_count'=>min($total,$n),'equipment_shortage'=>max(0,$n-$total),
            'equipment_coverage_percent'=>ConsumptionPolicy::coverage($total,$n),
            'equipment_morale_penalty'=>min(100,max(0,$n-$total)),
            'vehicles'=>$vehicles,'capacity_per_vehicle'=>self::VEHICLE_CAPACITY,
            'theoretical_capacity'=>$capacity,'capacity_overflow'=>$overflow,
            'capacity_covered_count'=>$covered,'capacity_shortage'=>$n-$covered,
            'allocation_policy'=>null,'combat_effectiveness'=>null,'loss_policy'=>null,'vehicle_combat_policy'=>null];
    }
}
