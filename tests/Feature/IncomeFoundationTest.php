<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Application\Empire\EmpireService;
use App\Application\Empire\RewardService;
use App\Application\Empire\ScoutService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Empire\ScoutPolicy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IncomeFoundationTest extends TestCase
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
    public function test_authenticated_scout_income_replay_and_conservation(): void
    {
        $rules=new RulesetStore(); $rounds=new RoundService($rules); $auth=new AuthenticationService();
        $a=(new AccountService())->provisionLocal('IncomeTester','a long local passphrase');
        self::assertNotNull($a);
        $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        $start=$now+5;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        $id=(new EmpireService($rules))->initializeSynthetic($round,(int)$a->id);
        self::assertNotNull($id);
        $calls=0; $seed=str_repeat('a',64);
        $s=new ScoutService($rules,$auth,function () use (&$calls,$seed): string { ++$calls; return $seed; });
        self::assertNull($s->scout($round,0,'scout-request-0001','ACT-001',5));
        self::assertTrue($auth->login('IncomeTester','a long local passphrase','127.0.0.8'));
        self::assertNull($s->scout($round,0,'scout-request-0001','ACT-001',5));
        self::assertSame(0,$calls);
        $rewards=new RewardService($rules,$auth);
        $poll=$rewards->vote($round,0,'poll-request-00001','A');
        self::assertNotNull($poll);
        self::assertNull($s->scout($round,1,'poll-request-00001','ACT-001',5));
        $receipt=$s->scout($round,1,'scout-request-0001','ACT-001',5);
        self::assertNotNull($receipt);
        $draw=ScoutPolicy::recruit('ACT-001',5,$seed);
        self::assertSame($draw['crew'],(int)$receipt['crew_recruited']);
        self::assertSame($draw['enforcers'],(int)$receipt['enforcers_recruited']);
        self::assertEquals($receipt,$s->scout($round,1,'scout-request-0001','ACT-001',5));
        self::assertNull($s->scout($round,1,'scout-request-0001','ACT-002',5));
        self::assertNull($rewards->payout($round,2,'scout-request-0001',40));
        self::assertSame(1,$calls);
        self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
        self::assertSame(10813,(int)DB::table('empires')->where('id',$id)->value('cash_cents'));
        self::assertSame(1250,(int)$receipt['income']['gross_cents']);
        self::assertSame(437,(int)$receipt['income']['crew_share_cents']);
        self::assertSame(813,(int)$receipt['income']['retained_cents']);
        self::assertSame(1,(int)$receipt['income']['pre_crew']);
        self::assertSame(1,DB::table('empire_income_receipts')->where('empire_id',$id)->count());
        self::assertSame(10813,(int)DB::table('empire_asset_deltas')->where('empire_id',$id)->where('asset_id','RES-001')->sum('delta'));
        foreach ([
            fn()=>DB::table('empire_income_receipts')->where('empire_id',$id)->update(['gross_cents'=>1]),
            fn()=>DB::table('empires')->where('id',$id)->update(['cash_cents'=>20000,'revision'=>3]),
        ] as $bad) {
            try { DB::transaction($bad,1); self::fail('Expected DB denial.'); }
            catch (\Illuminate\Database\QueryException $e) { self::assertNotEmpty($e->getCode()); }
        }
        self::assertSame(1+$draw['crew'],(int)DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-003')->value('quantity'));
        self::assertSame(1+$draw['enforcers'],(int)DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-004')->value('quantity'));
        self::assertSame(1,DB::table('empire_scout_receipts')->where('empire_id',$id)->count());
        $auth->logout();
        self::assertNull($s->scout($round,2,'scout-request-0002','ACT-001',1));
    }
}
