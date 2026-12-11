<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EmpireFoundationTest extends TestCase
{
    private bool $fixtureTransaction=false;
    protected function setUp(): void
    {
        parent::setUp();
        (new RulesetStore())->requireTestDatabase();
        self::assertSame(180007,(int)DB::selectOne("select current_setting('server_version_num') as version")->version);
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        $this->fixtureTransaction=true;
    }
    protected function tearDown(): void
    {
        if ($this->fixtureTransaction) { DB::rollBack(); }
        parent::tearDown();
    }

    public function test_round_scoped_initialization_and_immutable_ledger(): void
    {
        $rules=new RulesetStore();
        $rounds=new RoundService($rules);
        $service=new EmpireService($rules);
        $a=(new AccountService())->provisionLocal('EmpireTester','a long local passphrase');
        $b=(new AccountService())->provisionLocal('EmpireOther','a long local passphrase');
        self::assertNotNull($a); self::assertNotNull($b);
        $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        $start=$now+5;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
        self::assertNull($service->initializeSynthetic($round,(int)$a->id));
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        self::assertNull($service->initializeSynthetic($round,(int)$b->id));
        $id=$service->initializeSynthetic($round,(int)$a->id);
        self::assertNotNull($id);
        self::assertSame($id,$service->initializeSynthetic($round,(int)$a->id));
        $e=DB::table('empires')->where('id',$id)->first();
        self::assertSame(10000,(int)$e->cash_cents);
        self::assertSame(0,(int)$e->turns);
        self::assertSame($start,(int)$e->turn_boundary);
        self::assertSame(11,DB::table('empire_inventory')->where('empire_id',$id)->count());
        self::assertSame(1,DB::table('empire_events')->where('empire_id',$id)->count());
        self::assertSame(13,DB::table('empire_asset_deltas')->where('empire_id',$id)->count());
        $r=$service->reconcileSynthetic($round,(int)$a->id,0);
        self::assertNotNull($r);
        self::assertSame(0,$r['granted']);
        self::assertSame(0,$r['revision']);
        self::assertNull($service->reconcileSynthetic($round,(int)$a->id,1));
        self::assertNull($service->reconcileSynthetic($round,(int)$b->id,0));
        foreach ([
            fn()=>DB::table('empires')->where('id',$id)->update(['cash_cents'=>-1]),
            fn()=>DB::table('empire_inventory')->where('empire_id',$id)->update(['quantity'=>-1]),
            fn()=>DB::table('empire_events')->where('empire_id',$id)->delete(),
        ] as $bad) {
            try { DB::transaction($bad,1); self::fail('Expected DB denial.'); }
            catch (QueryException $e) { self::assertNotEmpty($e->getCode()); }
        }
        self::assertSame(10000,(int)DB::table('empire_asset_deltas')->where('empire_id',$id)->where('asset_id','RES-001')->sum('delta'));
    }
}
