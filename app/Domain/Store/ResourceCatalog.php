<?php
declare(strict_types=1);
namespace App\Domain\Store;

use App\Domain\Empire\CheckedAmount;

/** Recorded edition references, not executable store rules. All amounts integer cents. */
final class ResourceCatalog
{
    public const JULY='pw5-july-2001';
    public const JUNE='pw5-june-2001';
    public const EVIDENCE_BLOB='fa46bcdb7ed003a3dda7461408e36111d65435ee';
    public const RC1_BLOB='1ad13996f49ccd00ba022d5413a4aa716a9671c3';
    public const RESOURCES=[
        'RES-001'=>['Cash','cents','cash'], 'RES-002'=>['Turns','integer','turns'],
        'RES-003'=>['Income crew','integer','inventory'], 'RES-004'=>['Enforcers','integer','inventory'],
        'RES-005'=>['Basic supplies','integer','inventory'], 'RES-006'=>['Trade goods','integer','inventory'],
        'RES-007'=>['Beverages','integer','inventory'], 'RES-008'=>['Medicine','crates','inventory'],
        'RES-009'=>['Low-riders','integer','inventory'], 'RES-010'=>['Tier I equipment','integer','inventory'],
        'RES-011'=>['Tier II equipment','integer','inventory'], 'RES-012'=>['Tier III equipment','integer','inventory'],
        'RES-013'=>['Tier IV equipment','integer','inventory'], 'RES-014'=>['Total equipment','integer','derived'],
    ];
    public const STORES=['STORE-001'=>'Corner Store','STORE-002'=>'Armory','STORE-003'=>'Chop Shop','STORE-004'=>'Street Market'];
    // Store, June buy/sell, July buy/sell. Null never means free or zero.
    private const PRICES=[
        'RES-005'=>['STORE-001',100,null,100,null],
        'RES-008'=>['STORE-001',2000,null,2000,null],
        'RES-007'=>['STORE-001',200,null,200,null],
        'RES-004'=>['STORE-002',100000,null,100000,null],
        'RES-010'=>['STORE-002',5000,3800,25000,18800],
        'RES-011'=>['STORE-002',45000,33800,125000,39800],
        'RES-012'=>['STORE-002',125000,93800,250000,187500],
        'RES-013'=>['STORE-002',350000,262500,550000,412500],
        'RES-009'=>['STORE-003',500000,300000,500000,300000],
        'RES-006'=>['STORE-004',1000,300,1000,300],
    ];

    public static function entries(string $edition): array
    {
        if (!in_array($edition,[self::JUNE,self::JULY],true)) { throw new \DomainException('Unknown catalog edition.'); }
        $july=$edition===self::JULY; $out=[];
        foreach (self::PRICES as $id=>[$store,$jb,$js,$yb,$ys]) {
            $buy=$july?$yb:$jb; $sell=$july?$ys:$js;
            $out[$id]=['resource'=>$id,'store'=>$store,'buy'=>$buy,'sell'=>$sell,'salePermitted'=>$sell!==null,
                'saleEvidence'=>$sell!==null?'recorded-price':($july?'recorded-prohibition':'no-permitted-sale-recorded'),
                'source'=>$july?'SRC-001':'SRC-002','priceStatus'=>$jb===$yb && $js===$ys?'C':'V',
                'anomaly'=>$july && $id==='RES-011'?'resale-39800-cents-unresolved':null];
        }
        return $out;
    }

    public static function policies(string $edition): array
    {
        self::entries($edition);
        return ['recordedPurchaseTurnCost'=>$edition===self::JUNE?0:null,'recordedSaleTurnCost'=>null,
            'quantityLimits'=>null,'resaleAnomalyCorroboration'=>null,'executablePurchaseTurnCost'=>null,
            'executableSaleTurnCost'=>null,'transactionsEnabled'=>false];
    }

    /** Pure reference arithmetic, not a binding quote, authorization or mutation. */
    public static function referenceTotal(string $edition,string $store,string $resource,string $direction,mixed $quantity): int
    {
        $entry=self::entries($edition)[$resource]??null;
        if (!is_int($quantity) || $quantity<=0 || !$entry || $entry['store']!==$store || !in_array($direction,['buy','sell'],true)) {
            throw new \DomainException('Invalid catalog reference.');
        }
        $price=$entry[$direction];
        if ($price===null || ($direction==='sell' && !$entry['salePermitted'])) { throw new \DomainException('Price or direction unavailable.'); }
        return CheckedAmount::multiply($price,$quantity);
    }

    /** No transaction policy approved. Even known prices cannot authorize a command. */
    public static function requireTransactions(string $edition): never
    {
        self::entries($edition);
        throw new \DomainException('Store transactions disabled; unresolved policies.');
    }
}
