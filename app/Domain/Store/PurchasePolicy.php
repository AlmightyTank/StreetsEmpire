<?php
declare(strict_types=1);
namespace App\Domain\Store;

use App\Domain\Empire\CheckedAmount as A;
use App\Domain\Empire\ConsumptionPolicy;
use App\Domain\Rules\CanonicalJson;

final class PurchasePolicy
{
    public const MAX_QUANTITY=1000000;
    public const TURN_COST=0;

    public static function catalogHash(): string { static $hash=null; return $hash??=CanonicalJson::hash(CatalogFixture::manifest()); }

    public static function settle(int $cash,array $stock,int $payout,int $crewMorale,int $enforcerMorale,string $catalogHash,string $store,string $resource,mixed $quantity): array
    {
        if (!hash_equals(self::catalogHash(),$catalogHash) || !is_int($quantity) || $quantity<1 || $quantity>self::MAX_QUANTITY
            || $crewMorale<0 || $crewMorale>100 || $enforcerMorale<0 || $enforcerMorale>100 || !isset($stock[$resource]) || !is_int($stock[$resource])) {
            throw new \DomainException('Invalid purchase inputs.');
        }
        $cost=ResourceCatalog::referenceTotal(ResourceCatalog::JULY,$store,$resource,'buy',$quantity);
        $before=$stock[$resource]; $stock[$resource]=A::add($before,$quantity);
        $after=A::subtract($cash,$cost);
        $coverage=ConsumptionPolicy::coverageScores($stock,$payout);
        return ['catalog_hash'=>$catalogHash,'store_id'=>$store,'resource_id'=>$resource,'quantity'=>$quantity,
            'unit_cents'=>intdiv($cost,$quantity),'cost_cents'=>$cost,'cash_before'=>$cash,'cash_after'=>$after,
            'stock_before'=>$before,'stock_after'=>$stock[$resource],'turn_cost'=>self::TURN_COST,
            'crew_morale_before'=>$crewMorale,'enforcer_morale_before'=>$enforcerMorale,
            'crew_morale_after'=>$coverage['crew_after'],'enforcer_morale_after'=>$coverage['enforcer_after']];
    }
}
