<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Store\PurchasePolicy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PurchaseFoundationTest extends TestCase
{
    public function test_purchase_replay_denial_and_rollback(): void
    {
        $rules=new RulesetStore(); $rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $rounds=new RoundService($rules);$auth=new AuthenticationService();
            $a=(new AccountService())->provisionLocal('PurchaseTester','a long local passphrase');
            self::assertNotNull($a);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $start=$now+5;
            $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,false,false,false,true);
            self::assertTrue($rounds->advanceSynthetic($round,0));
            self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($round,1));
            $id=(new EmpireService($rules))->initializeSynthetic($round,(int)$a->id);
            self::assertNotNull($id);
            $s=new PurchaseService($rules,$auth);$hash=PurchasePolicy::catalogHash();
            self::assertNull($s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',100));
            self::assertTrue($auth->login('PurchaseTester','a long local passphrase','127.0.0.11'));
            self::assertNull($s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',101));
            self::assertNull($s->buy($round,0,'purchase-request-01',str_repeat('0',64),'STORE-001','RES-005',100));
            self::assertSame(0,DB::table('empire_purchase_receipts')->where('empire_id',$id)->count());
            $r=$s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',100);
            self::assertNotNull($r);
            self::assertSame(0,(int)$r['cash_after']);self::assertSame(110,(int)$r['stock_after']);
            self::assertEquals($r,$s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',100));
            self::assertNull($s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',99));
            self::assertNull((new RewardService($rules,$auth))->vote($round,1,'purchase-request-01','A'));
            self::assertNull($s->buy($round,1,'purchase-request-02',$hash,'STORE-001','RES-005',1));
            self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
            self::assertSame(1,DB::table('empire_purchase_receipts')->where('empire_id',$id)->count());
            DB::statement('SET CONSTRAINTS purchase_receipt_required IMMEDIATE');
            DB::statement('SET CONSTRAINTS purchase_receipt_required DEFERRED');
            foreach ([
                fn()=>DB::table('empire_purchase_receipts')->where('empire_id',$id)->delete(),
                fn()=>DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-005')->update(['quantity'=>111]),
            ] as $bad) {
                try { DB::transaction($bad,1);self::fail('Expected database denial.'); }
                catch (\Illuminate\Database\QueryException $ex) { self::assertNotEmpty($ex->getCode()); }
            }
            $auth->logout();
            self::assertNull($s->buy($round,0,'purchase-request-01',$hash,'STORE-001','RES-005',100));
        } finally { DB::rollBack(); }
    }
}
