<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\PartialValuationService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\SaleService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Store\SalePolicy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PartialValuationTest extends TestCase
{
    public function test_authenticated_revision_bound_partial_valuation(): void
    {
        $rules=new RulesetStore(); $rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $rounds=new RoundService($rules);$auth=new AuthenticationService();
            $a=(new AccountService())->provisionLocal('ValuationTester','a long local passphrase');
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
            $v=new PartialValuationService($rules,$auth);
            self::assertNull($v->snapshot($round,0));
            self::assertTrue($auth->login('ValuationTester','a long local passphrase','127.0.0.14'));
            $initial=$v->snapshot($round,0);
            self::assertNotNull($initial);
            self::assertSame(285400,$initial['partial_net_worth_cents']);
            self::assertFalse($initial['is_complete']);self::assertFalse($initial['ranking_allowed']);
            self::assertNull($initial['complete_net_worth_cents']);
            self::assertNull($initial['breakdown']['RES-010']['value_cents']);
            self::assertSame($initial,$v->snapshot($round,0));
            $hash=SalePolicy::catalogHash();
            self::assertNotNull((new PurchaseService($rules,$auth))->buy($round,0,'valuation-buy-001',$hash,'STORE-004','RES-006',3));
            self::assertNull($v->snapshot($round,0));
            $after=$v->snapshot($round,1);
            self::assertNotNull($after);self::assertSame(283300,$after['partial_net_worth_cents']);
            self::assertNotNull((new SaleService($rules,$auth))->sell($round,1,'valuation-sale-01',$hash,'STORE-004','RES-006',4));
            $after=$v->snapshot($round,2);
            self::assertNotNull($after);self::assertSame(283300,$after['partial_net_worth_cents']);
            self::assertNotNull((new SaleService($rules,$auth))->sell($round,2,'valuation-sale-02',$hash,'STORE-002','RES-010',1));
            $after=$v->snapshot($round,3);
            self::assertNotNull($after);self::assertSame(302100,$after['partial_net_worth_cents']);
            self::assertSame(0,$after['breakdown']['RES-010']['quantity']);
            self::assertNull($after['breakdown']['RES-010']['value_cents']);
            self::assertSame(4,DB::table('empire_events')->where('empire_id',$id)->count());
            $auth->logout();
            self::assertNull($v->snapshot($round,3));
        } finally { DB::rollBack(); }
    }
}
