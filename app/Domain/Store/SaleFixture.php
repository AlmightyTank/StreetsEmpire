<?php
declare(strict_types=1);
namespace App\Domain\Store;

final class SaleFixture
{
    public const REVISION='SE-SYNTHETIC-SALE-01';
    public static function manifest(): \stdClass
    {
        $m=PurchaseFixture::manifest();
        $m->revision=self::REVISION;
        $m->provenance=(object)['status'=>'P','source'=>'SE-STORE-01 synthetic sale policy; recorded July resale prices'];
        $m->purchasing->sellingEnabled=true;
        $m->selling=(object)['catalogRevision'=>CatalogFixture::REVISION,'catalogHash'=>SalePolicy::catalogHash(),
            'edition'=>ResourceCatalog::JULY,'turnCost'=>SalePolicy::TURN_COST,'maxQuantity'=>SalePolicy::MAX_QUANTITY,
            'historicalTurnCost'=>null,'historicalQuantityLimits'=>null,'settlement'=>'credit cash and debit stock; recompute coverage; no income, consumption, turn accrual or retention checkpoint'];
        return $m;
    }
}
