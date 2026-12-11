<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Empire\EmpireService;
use App\Application\Empire\EquipmentInventoryService;
use App\Application\Empire\PurchaseService;
use App\Application\Empire\SaleService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Store\SalePolicy;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EquipmentInventoryTest extends TestCase
{
    public function test_authenticated_projection_tracks_store_ledger(): void
    {
        $rules=new RulesetStore(); $rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $rounds=new RoundService($rules);$auth=new AuthenticationService();
            $a=(new AccountService())->provisionLocal('EquipmentTester','a long local passphrase');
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
            $projection=new EquipmentInventoryService($rules,$auth);
            self::assertNull($projection->snapshot($round));
            self::assertTrue($auth->login('EquipmentTester','a long local passphrase','127.0.0.13'));
            $initial=$projection->snapshot($round);
            self::assertNotNull($initial);
            self::assertSame(1,$initial['total_equipment']);
            self::assertSame(100,$initial['equipment_coverage_percent']);
            self::assertSame(0,$initial['theoretical_capacity']);
            self::assertSame($initial,$projection->snapshot($round));
            $hash=SalePolicy::catalogHash();
            self::assertNotNull((new SaleService($rules,$auth))->sell($round,0,'equipment-sale-01',$hash,'STORE-002','RES-010',1));
            $after=$projection->snapshot($round);
            self::assertNotNull($after);
            self::assertSame(1,$after['revision']);
            self::assertSame(0,$after['total_equipment']);
            self::assertSame(1,$after['equipment_shortage']);
            self::assertSame(99,$after['enforcer_morale']);
            self::assertNotNull((new PurchaseService($rules,$auth))->buy($round,1,'equipment-buy-001',$hash,'STORE-002','RES-010',1));
            $after=$projection->snapshot($round);
            self::assertNotNull($after);
            self::assertSame(2,$after['revision']);
            self::assertSame(1,$after['total_equipment']);
            self::assertSame(100,$after['enforcer_morale']);
            self::assertSame(3,DB::table('empire_events')->where('empire_id',$id)->count());
            $auth->logout();
            self::assertNull($projection->snapshot($round));
        } finally { DB::rollBack(); }
    }
}
