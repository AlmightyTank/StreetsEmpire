<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Application\Empire\EmpireService;
use App\Application\Empire\ProductionService;
use App\Application\Empire\RewardService;
use App\Application\Empire\ScoutService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ProductionFoundationTest extends TestCase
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
    public function test_production_settlement_and_replay(): void
    {
        $rules=new RulesetStore(); $rounds=new RoundService($rules); $auth=new AuthenticationService();
        $a=(new AccountService())->provisionLocal('ProductionTester','a long local passphrase');
        self::assertNotNull($a);
        $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        $start=$now+5;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        $id=(new EmpireService($rules))->initializeSynthetic($round,(int)$a->id);
        self::assertNotNull($id);
        $s=new ProductionService($rules,$auth);
        self::assertNull($s->produce($round,0,'produce-request-01',5));
        self::assertTrue($auth->login('ProductionTester','a long local passphrase','127.0.0.9'));
        self::assertNull($s->produce($round,0,'produce-request-01',5));
        $rewards=new RewardService($rules,$auth);
        self::assertNotNull($rewards->vote($round,0,'poll-request-00001','A'));
        self::assertNull($s->produce($round,1,'poll-request-00001',5));
        $receipt=$s->produce($round,1,'produce-request-01',5);
        self::assertNotNull($receipt);
        self::assertSame(5,(int)$receipt['produced']);
        self::assertSame(1250,(int)$receipt['gross_cents']);
        self::assertSame(437,(int)$receipt['crew_share_cents']);
        self::assertSame(813,(int)$receipt['retained_cents']);
        self::assertEquals($receipt,$s->produce($round,1,'produce-request-01',5));
        self::assertNull($s->produce($round,1,'produce-request-01',4));
        self::assertNull($rewards->payout($round,2,'produce-request-01',40));
        self::assertNull((new ScoutService($rules,$auth))->scout($round,2,'produce-request-01','ACT-001',1));
        self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
        self::assertSame(10813,(int)DB::table('empires')->where('id',$id)->value('cash_cents'));
        self::assertSame(6,(int)DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-006')->value('quantity'));
        self::assertSame(1,DB::table('empire_production_receipts')->where('empire_id',$id)->count());
        foreach ([
            fn()=>DB::table('empire_production_receipts')->where('empire_id',$id)->delete(),
            fn()=>DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-006')->update(['quantity'=>99]),
        ] as $bad) {
            try { DB::transaction($bad,1); self::fail('Expected DB denial.'); }
            catch (\Illuminate\Database\QueryException $e) { self::assertNotEmpty($e->getCode()); }
        }
        $auth->logout();
        self::assertNull($s->produce($round,2,'produce-request-02',1));
    }
}
