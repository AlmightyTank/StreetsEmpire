<?php
declare(strict_types=1);
namespace App\Domain\Store;

use App\Domain\Rules\CanonicalJson;

/** Catalog-only revision. Deliberately not a playable round fixture. */
final class CatalogFixture
{
    public const REVISION='SE-SYNTHETIC-CATALOG-01';

    public static function manifest(): \stdClass
    {
        $resources=[];
        foreach (ResourceCatalog::RESOURCES as $id=>[$label,$unit,$storage]) {
            $resources[]=(object)['id'=>$id,'label'=>$label,'unit'=>$unit,'storage'=>$storage];
        }
        $editions=[];
        foreach ([ResourceCatalog::JUNE,ResourceCatalog::JULY] as $edition) {
            $editions[]=(object)['edition'=>$edition,'entries'=>array_map(fn($row)=>(object)$row,array_values(ResourceCatalog::entries($edition))),
                'policies'=>(object)ResourceCatalog::policies($edition)];
        }
        return (object)['schemaVersion'=>1,'revision'=>self::REVISION,'targetEdition'=>'synthetic-only','kind'=>'synthetic',
            'live_activation'=>false,'roundEligible'=>false,'transactionsEnabled'=>false,
            'provenance'=>(object)['status'=>'recorded-reference-not-independently-verified','referenceRevision'=>'SE-RC1-20261210',
                'rc1GitBlob'=>ResourceCatalog::RC1_BLOB,'evidenceGitBlob'=>ResourceCatalog::EVIDENCE_BLOB,
                'evidencePath'=>'docs/pw5-reconstruction/v0.0C-economy-resources-stores.md',
                'sources'=>[(object)['id'=>'SRC-001','url'=>'https://gamefaqs.gamespot.com/webonly/916664-pimp-war/faqs/12775'],
                    (object)['id'=>'SRC-002','url'=>'https://gamefaqs.gamespot.com/webonly/916664-pimp-war/faqs/12603']]],
            'resources'=>$resources,'stores'=>(object)ResourceCatalog::STORES,'editions'=>$editions];
    }

    public static function verify(string $bytes,string $hash): void
    {
        $expected=CanonicalJson::encode(self::manifest());
        if ($bytes!==$expected || !hash_equals(CanonicalJson::hash(self::manifest()),$hash)) {
            throw new \LogicException('Untrusted catalog revision.');
        }
    }
}
