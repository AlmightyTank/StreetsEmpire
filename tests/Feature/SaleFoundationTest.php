<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\SaleService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Store\SalePolicy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SaleFoundationTest extends TestCase
{
    public function test_sale_replay_denial_and_rollback(): void
    {
        $rules=new RulesetStore(); $rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $rounds=new RoundService($rules);$auth=new AuthenticationService();
            $a=(new AccountService())->provisionLocal('SaleTester','a long local passphrase');
            self::assertNotNull($a);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $start=$now+5;
            $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,false,false,false,false,true);
            self::assertTrue($rounds->advanceSynthetic($round,0));
            self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($round,1));
            $id=(new EmpireService($rules))->initializeSynthetic($round,(int)$a->id);
            self::assertNotNull($id);
            $s=new SaleService($rules,$auth);$b=new PurchaseService($rules,$auth);$hash=SalePolicy::catalogHash();
            self::assertNull($s->sell($round,0,'selling-request-01',$hash,'STORE-004','RES-006',1));
            self::assertTrue($auth->login('SaleTester','a long local passphrase','127.0.0.12'));
            self::assertNull($s->sell($round,0,'selling-request-01',$hash,'STORE-004','RES-006',2));
            self::assertNull($s->sell($round,0,'selling-request-01',$hash,'STORE-001','RES-005',1));
            self::assertNull($s->sell($round,0,'selling-request-01',str_repeat('0',64),'STORE-004','RES-006',1));
            self::assertNotNull($b->buy($round,0,'purchase-request-01',$hash,'STORE-004','RES-006',3));
            self::assertNull($s->sell($round,1,'purchase-request-01',$hash,'STORE-004','RES-006',4));
            $r=$s->sell($round,1,'selling-request-01',$hash,'STORE-004','RES-006',4);
            self::assertNotNull($r);
            self::assertSame(8200,(int)$r['cash_after']);self::assertSame(0,(int)$r['stock_after']);
            self::assertSame(0,(int)$r['crew_morale_after']);
            self::assertEquals($r,$s->sell($round,1,'selling-request-01',$hash,'STORE-004','RES-006',4));
            self::assertNull($s->sell($round,1,'selling-request-01',$hash,'STORE-004','RES-006',3));
            self::assertNull($b->buy($round,2,'selling-request-01',$hash,'STORE-004','RES-006',1));
            self::assertNull((new RewardService($rules,$auth))->vote($round,2,'selling-request-01','A'));
            self::assertNull($s->sell($round,2,'selling-request-02',$hash,'STORE-004','RES-006',1));
            self::assertSame(0,(int)DB::table('empires')->where('id',$id)->value('turns'));
            self::assertSame(1,DB::table('empire_sale_receipts')->where('empire_id',$id)->count());
            DB::statement('SET CONSTRAINTS purchase_receipt_required IMMEDIATE');
            DB::statement('SET CONSTRAINTS purchase_receipt_required DEFERRED');
            foreach ([
                fn()=>DB::table('empire_sale_receipts')->where('empire_id',$id)->delete(),
                fn()=>DB::table('empire_inventory')->where('empire_id',$id)->where('resource_id','RES-006')->update(['quantity'=>1]),
            ] as $bad) {
                try { DB::transaction($bad,1);self::fail('Expected database denial.'); }
                catch (\Illuminate\Database\QueryException $ex) { self::assertNotEmpty($ex->getCode()); }
            }
            $auth->logout();
            self::assertNull($s->sell($round,1,'selling-request-01',$hash,'STORE-004','RES-006',4));
        } finally { DB::rollBack(); }
    }
}
