<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\LifecycleService;
use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LifecycleFoundationTest extends TestCase
{
    public function test_personal_intervals_survive_departure_and_rejoin(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $accounts=new AccountService();$auth=new AuthenticationService();$rounds=new RoundService($rules);
            $a=$accounts->provisionLocal('HistoryFounder','a long local passphrase');
            $b=$accounts->provisionLocal('HistoryMember','another local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;$start=$now+10;
            $r=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,saleFixture:true);
            self::assertTrue($rounds->advanceSynthetic($r,0));
            foreach ([$a,$b] as $account) { self::assertNotNull($rounds->reserveSynthetic($r,(int)$account->id)); }
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($r,1));
            $empires=new EmpireService($rules);
            foreach ([$a,$b] as $account) { self::assertNotNull($empires->initializeSynthetic($r,(int)$account->id)); }
            $f=new AllianceFoundationService($rules,$auth);$h=new LifecycleService($rules,$auth);
            self::assertTrue($auth->login('HistoryFounder','a long local passphrase','127.0.0.91'));
            $created=$f->appendFixture($r,null,'fixture_create',null,2,0,'history-create-01');self::assertNotNull($created);$aid=$created['alliance_id'];
            self::assertCount(1,$h->page($r)['items']);$auth->logout();
            self::assertTrue($auth->login('HistoryMember','another local passphrase','127.0.0.92'));
            self::assertSame([],$h->page($r)['items']);
            self::assertNotNull($f->appendFixture($r,$aid,'fixture_join',0,2,0,'history-join-0001'));
            self::assertNotNull($f->appendFixture($r,$aid,'fixture_leave',1,2,0,'history-leave-001'));
            self::assertNull($f->view($r,$aid));self::assertSame('fixture_leave',$h->page($r)['items'][0]['departure_kind']);
            self::assertNotNull($f->appendFixture($r,$aid,'fixture_join',2,2,0,'history-join-0002'));
            $page=$h->page($r,0,1);self::assertNotNull($page['next_after']);self::assertCount(1,$page['items']);
            $next=$h->page($r,$page['next_after'],1);self::assertNull($next['items'][0]['departure_kind']);
            self::assertSame('active',$next['lifecycle']);self::assertNull($h->page($r,0,26));
            $auth->logout();self::assertNull($h->page($r));
        } finally { DB::rollBack(); }
    }
}
