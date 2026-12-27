<?php
declare(strict_types=1);
namespace Tests\Support;

use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;

/**
 * Gives a test its own PostgreSQL schema inside the disposable test database. Tests that must commit
 * (other connections cannot see uncommitted rows) leave nothing behind for the rest of the suite.
 */
trait IsolatedSchema
{
    private const PASSWORD='a long local passphrase';
    private ?string $schema=null;

    private function openSchema(): void
    {
        (new RulesetStore())->requireTestDatabase();
        $name='se_iso_'.bin2hex(random_bytes(6));
        DB::statement("CREATE SCHEMA $name");
        $this->schema=$name;
        config(['database.connections.pgsql.search_path'=>$name]);
        DB::purge('pgsql');
        self::assertSame($name,DB::selectOne('select current_schema() as name')->name);
    }

    private function closeSchema(): void
    {
        if ($this->schema===null) { return; }
        config(['database.connections.pgsql.search_path'=>'public']);
        DB::purge('pgsql');
        DB::statement("DROP SCHEMA {$this->schema} CASCADE");
        $this->schema=null;
    }

    private function migrateSchema(): void
    {
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
    }

    private function clock(): int
    {
        return (int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
    }

    /** @return list<int> account IDs */
    private function accounts(string $prefix,int $count): array
    {
        $ids=[];
        for ($i=0;$i<$count;$i++) {
            $a=(new AccountService())->provisionLocal($prefix.$i,self::PASSWORD);
            self::assertNotNull($a);$ids[]=(int)$a->id;
        }
        return $ids;
    }

    /** An active round at revision 2 with one empire per account. @return array{int,list<int>} */
    private function activeRound(string $prefix,int $players): array
    {
        $rules=new RulesetStore();$rounds=new RoundService($rules);
        $accounts=$this->accounts($prefix,$players);
        $now=$this->clock();$start=$now+3;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,$players,saleFixture:true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        foreach ($accounts as $id) { self::assertNotNull($rounds->reserveSynthetic($round,$id)); }
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        $empires=[];
        foreach ($accounts as $id) {
            $empire=(new EmpireService($rules))->initializeSynthetic($round,$id);
            self::assertNotNull($empire);$empires[]=$empire;
        }
        return [$round,$empires];
    }

    /** Runs a callback signed in as one player in this process. */
    private function as(string $login,\Closure $action): mixed
    {
        $auth=new AuthenticationService();
        self::assertTrue($auth->login($login,self::PASSWORD,'127.0.2.1'));
        try { return $action($auth); }
        finally { $auth->logout(); }
    }

    private function revision(int $empire): int
    {
        return (int)DB::table('empires')->where('id',$empire)->value('revision');
    }
}
