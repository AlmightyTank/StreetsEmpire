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
        $this->artisan('migrate', ['--force'=>true])->assertExitCode(0);
        $this->artisan('migrate', ['--force'=>true])->assertExitCode(0);
        foreach (['sessions','cache','cache_locks','jobs','failed_jobs'] as $table) {
            self::assertTrue(Schema::hasTable($table));
        }
        $this->get('/ready')->assertOk()->assertJson(['status'=>'ready','gameplay'=>'disabled']);
    }
}
