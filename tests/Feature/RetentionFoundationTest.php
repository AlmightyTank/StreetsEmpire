<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\ProductionService;
use App\Application\Empire\RewardService;
use App\Application\Empire\RetentionService;
use App\Application\Empire\ScoutService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RetentionFoundationTest extends TestCase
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

    public function test_checkpoint_and_replay(): void
    {
        $rules=new RulesetStore(); $rounds=new RoundService($rules); $auth=new AuthenticationService();
        $a=(new AccountService())->provisionLocal('RetentionTester','a long local passphrase');
        self::assertNotNull($a);
        $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        $start=$now+5;
        $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,false,false,true);
        self::assertTrue($rounds->advanceSynthetic($round,0));
        self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
        self::assertTrue($rounds->advanceSynthetic($round,1));
        $id=(new EmpireService($rules))->initializeSynthetic($round,(int)$a->id);
        self::assertNotNull($id);
        $retention=new RetentionService($rules,$auth);
        self::assertNull($retention->checkpoint($round,0,0));
        $produce=new ProductionService($rules,$auth);
        self::assertNull($produce->produce($round,0,'consume-produce-01',1));
        self::assertTrue($auth->login('RetentionTester','a long local passphrase','127.0.0.10'));
        self::assertNull($retention->checkpoint($round,0,0));
        self::assertNotNull((new RewardService($rules,$auth))->vote($round,0,'consume-poll-0001','A'));
        $r=$produce->produce($round,1,'consume-produce-01',2);
        self::assertNotNull($r);
        self::assertSame(3,$r['final_revision']);
        self::assertSame(20,$r['consumption']['flows']['RES-005']['carry_after']);
        self::assertEquals($r,$produce->produce($round,1,'consume-produce-01',2));
        $s=(new ScoutService($rules,$auth,fn()=>str_repeat('a',64)))->scout($round,3,'consume-scout-0001','ACT-001',3);
        self::assertNotNull($s);
        self::assertSame(5,$s['final_revision']);
        self::assertSame(50,$s['consumption']['flows']['RES-005']['carry_after']);
        self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
        self::assertSame(2,DB::table('empire_consumption_receipts')->where('empire_id',$id)->count());
        self::assertNull($retention->checkpoint($round,5,1));
        $d=$retention->checkpoint($round,5,0);
        self::assertNotNull($d);
        self::assertSame(6,(int)$d['result_revision']);
        self::assertEquals($d,$retention->checkpoint($round,5,0));
        self::assertNull($retention->checkpoint($round,6,0));
        self::assertSame(1,DB::table('empire_departure_receipts')->where('empire_id',$id)->count());
        self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
        DB::statement('SET CONSTRAINTS departure_receipt_required IMMEDIATE');
        // Force the normally deferred pairing checks within the rollback fixture.
        DB::statement('SET CONSTRAINTS consumption_pair_required IMMEDIATE');
        DB::statement('SET CONSTRAINTS consumption_pair_required DEFERRED');
        foreach ([
            fn()=>DB::table('empire_departure_receipts')->where('empire_id',$id)->delete(),
            fn()=>DB::table('empires')->where('id',$id)->update(['crew_morale'=>100,'revision'=>7]),
            fn()=>DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-005')->update(['quantity'=>99]),
        ] as $bad) {
            try { DB::transaction($bad,1); self::fail('Expected DB denial.'); }
            catch (\Illuminate\Database\QueryException $e) { self::assertNotEmpty($e->getCode()); }
        }
    }
}
