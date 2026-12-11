<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Tests\TestCase;

final class RewardFoundationTest extends TestCase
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
    private function denied(callable $fn): void
    {
        try { DB::transaction($fn,1); self::fail('Expected database rejection.'); }
        catch (QueryException $e) { self::assertNotEmpty($e->getCode()); }
    }
    public function test_rewards_and_payout_are_atomic_idempotent_and_round_scoped(): void
    {
        $rules=new RulesetStore();
        $rounds=new RoundService($rules);
        $empires=new EmpireService($rules);
        $auth=new AuthenticationService();
        $rewards=new RewardService($rules,$auth);
        $a=(new AccountService())->provisionLocal('RewardTester','a long local passphrase');
        self::assertNotNull($a);
        $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        // Trusted historical fixture only; actual next login is created by AuthenticationService.
        DB::table('synthetic_login_events')->insert(['account_id'=>$a->id,'session_hash'=>str_repeat('a',64),'login_epoch'=>$now-21601,'previous_login_epoch'=>null]);
        $start=$now+5;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        $id=$empires->initializeSynthetic($round,(int)$a->id);
        self::assertNotNull($id);
        self::assertNull($rewards->inactivity($round,0,'inactivity-req-001'));
        self::assertTrue($auth->login('RewardTester','a long local passphrase','127.0.0.7'));
        $r=$rewards->inactivity($round,0,'inactivity-req-001');
        self::assertNotNull($r);
        self::assertSame(6,(int)$r['granted']);
        self::assertEquals($r,$rewards->inactivity($round,0,'inactivity-req-001'));
        self::assertNull($rewards->inactivity($round,1,'inactivity-req-002'));
        self::assertNull($rewards->vote($round,0,'poll-request-00001','A'));
        $v=$rewards->vote($round,1,'poll-request-00001','A');
        self::assertNotNull($v);
        self::assertSame(5,(int)$v['granted']);
        self::assertEquals($v,$rewards->vote($round,1,'poll-request-00001','A'));
        self::assertNull($rewards->vote($round,1,'poll-request-00001','B'));
        self::assertNull($rewards->vote($round,2,'poll-request-00002','B'));
        self::assertNull($rewards->payout($round,2,'payout-request-001',100));
        $pay=$rewards->payout($round,2,'payout-request-001',40);
        self::assertNotNull($pay);
        self::assertSame(40,(int)$pay['payout_after']);
        self::assertSame(11,(int)$pay['turn_after']);
        $e=DB::table('empires')->where('id',$id)->first();
        self::assertSame(10000,(int)$e->cash_cents);
        self::assertSame(11,(int)$e->turns);
        self::assertSame(40,(int)$e->payout_percent);
        self::assertSame(3,(int)$e->revision);
        self::assertSame(11,(int)DB::table('empire_asset_deltas')->where('empire_id',$id)->where('asset_id','RES-002')->sum('delta'));
        self::assertSame(3,DB::table('empire_reward_receipts')->where('empire_id',$id)->count());
        $this->denied(fn()=>DB::table('empire_reward_receipts')->where('id',$v['id'])->delete());
        $this->denied(fn()=>DB::table('empires')->where('id',$id)->update(['turns'=>99,'revision'=>4]));
        // Force a database failure after the reward event and receipt have been inserted.
        DB::unprepared("CREATE FUNCTION se_test_reward_failure() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'Injected rollback'; END; \$\$; CREATE TRIGGER zz_test_reward_failure BEFORE UPDATE ON empires FOR EACH ROW EXECUTE FUNCTION se_test_reward_failure()");
        $this->denied(fn()=>$rewards->payout($round,3,'rollback-request-01',50));
        self::assertSame(3,DB::table('empire_reward_receipts')->where('empire_id',$id)->count());
        self::assertSame(4,DB::table('empire_events')->where('empire_id',$id)->count());
        self::assertSame(40,(int)DB::table('empires')->where('id',$id)->value('payout_percent'));
        DB::unprepared('DROP TRIGGER zz_test_reward_failure ON empires; DROP FUNCTION se_test_reward_failure()');
        $retry=$rewards->payout($round,3,'rollback-request-01',50);
        self::assertNotNull($retry);
        self::assertSame(50,(int)$retry['payout_after']);
        self::assertEquals($retry,$rewards->payout($round,3,'rollback-request-01',50));
        // Another round with the same account has no reservation/empire.
        $other=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,true);
        self::assertNull($rewards->payout($other,4,'rollback-request-01',50));
        $auth->logout();
        self::assertNull($rewards->payout($round,4,'payout-request-002',50));
    }
}
