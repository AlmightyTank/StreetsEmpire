<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Rules\RulesetStore;
use App\Domain\Store\CatalogFixture;
use App\Domain\Rules\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CatalogFoundationTest extends TestCase
{
    public function test_catalog_import_is_immutable_and_not_round_eligible(): void
    {
        $store=new RulesetStore();
        $store->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $id=$store->importSyntheticCatalog();
            self::assertSame($id,$store->importSyntheticCatalog());
            self::assertSame(CanonicalJson::hash(CatalogFixture::manifest()),$store->verifiedCatalog($id));
            self::assertSame(1,DB::table('rulesets')->where('revision',CatalogFixture::REVISION)->count());
            try { $store->verifiedSynthetic($id); self::fail('Catalog must not verify as round fixture.'); }
            catch (\LogicException $e) { self::assertSame('Unknown synthetic revision.',$e->getMessage()); }
            try {
                DB::transaction(fn()=>DB::table('rulesets')->where('id',$id)->update(['canonical_manifest'=>'{}']),1);
                self::fail('Immutable revision update accepted.');
            } catch (\Illuminate\Database\QueryException $e) { self::assertNotEmpty($e->getCode()); }
            self::assertSame(CanonicalJson::hash(CatalogFixture::manifest()),$store->verifiedCatalog($id));
        } finally { DB::rollBack(); }
    }
}
