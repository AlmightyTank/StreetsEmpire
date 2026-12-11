<?php
declare(strict_types=1);
namespace App\Domain\Store;

use App\Domain\Empire\RetentionFixture;

final class PurchaseFixture
{
    public const REVISION='SE-SYNTHETIC-PURCHASE-01';
    public static function manifest(): \stdClass
    {
        $m=RetentionFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'SE-STORE-01 synthetic purchase policy; recorded July prices'];
        $m->purchasing=(object)['catalogRevision'=>CatalogFixture::REVISION,'catalogHash'=>PurchasePolicy::catalogHash(),
            'edition'=>ResourceCatalog::JULY,'turnCost'=>PurchasePolicy::TURN_COST,'maxQuantity'=>PurchasePolicy::MAX_QUANTITY,
            'historicalTurnCost'=>null,'historicalQuantityLimits'=>null,'sellingEnabled'=>false,
            'settlement'=>'debit cash and credit stock; recompute coverage; no income, consumption, turn accrual or retention checkpoint'];
        return $m;
    }
}
