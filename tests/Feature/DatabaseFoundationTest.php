<?php
declare(strict_types=1);
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class DatabaseFoundationTest extends TestCase
{
    public function test_database_schema_and_readiness(): void
    {
        // Fail before any migration if not connected to the dedicated disposable test DB.
        self::assertSame('pgsql', config('database.default'));
        self::assertSame('test-db', config('database.connections.pgsql.host'));
        self::assertSame('streetsempire_test', DB::connection()->getDatabaseName());
        self::assertSame('streetsempire_test', DB::selectOne('select current_database() as name')->name);
        self::assertSame(180007, (int) DB::selectOne("select current_setting('server_version_num') as version")->version);
        $this->artisan('migrate', ['--force'=>true])->assertExitCode(0);
        $before = DB::table('migrations')->orderBy('id')->get()->toArray();
        self::assertNotEmpty($before);
        $this->artisan('migrate', ['--force'=>true])->assertExitCode(0);
        self::assertEquals($before, DB::table('migrations')->orderBy('id')->get()->toArray());
        foreach (['sessions','cache','cache_locks','jobs','failed_jobs','accounts','account_sessions','account_login_buckets','rulesets','rule_approvals','rounds','round_registrations','empires','empire_inventory','empire_events','empire_asset_deltas','synthetic_login_events','empire_reward_receipts','empire_scout_receipts','empire_income_receipts','empire_production_receipts','empire_consumption_receipts','empire_departure_receipts','empire_purchase_receipts','empire_sale_receipts','synthetic_encounters','empire_skirmish_receipts'] as $table) {
            self::assertTrue(Schema::hasTable($table));
        }
        $this->get('/ready')->assertOk()->assertJson(['status'=>'ready','gameplay'=>'disabled']);
    }
}
