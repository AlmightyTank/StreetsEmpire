<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Alliance\AdministrationService;
use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\VisibilityService;
use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class VisibilityFoundationTest extends TestCase
{
    public function test_relationship_and_message_privacy(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $accounts=new AccountService();$auth=new AuthenticationService();$rounds=new RoundService($rules);
            $a=$accounts->provisionLocal('VisibilityFounder','a long local passphrase');
            $b=$accounts->provisionLocal('VisibilityMember','another local passphrase');
            $c=$accounts->provisionLocal('VisibilityOutsider','third long local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);self::assertNotNull($c);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;$start=$now+10;
            $r=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,3,saleFixture:true);
            self::assertTrue($rounds->advanceSynthetic($r,0));
            foreach ([$a,$b,$c] as $account) { self::assertNotNull($rounds->reserveSynthetic($r,(int)$account->id)); }
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($r,1));
            $empires=new EmpireService($rules);$ids=[];
            foreach ([$a,$b,$c] as $account) { $id=$empires->initializeSynthetic($r,(int)$account->id);self::assertNotNull($id);$ids[]=$id; }
            [$founder,$member,$outsider]=$ids;
            $before=DB::table('empires')->where('round_id',$r)->orderBy('id')->get()->toArray();
            $foundation=new AllianceFoundationService($rules,$auth);$v=new VisibilityService($rules,$auth);$admin=new AdministrationService($rules,$auth);
            self::assertTrue($auth->login('VisibilityFounder','a long local passphrase','127.0.0.81'));
            $created=$foundation->appendFixture($r,null,'fixture_create',null,2,0,'visible-create-01');self::assertNotNull($created);$aid=$created['alliance_id'];
            self::assertNull($v->append($r,$aid,'enemy_add',2,0,0,-1,'visible-self-0001',$founder));
            $enemy=$v->append($r,$aid,'enemy_add',2,0,0,-1,'visible-enemy-001',$outsider);self::assertNotNull($enemy);
            self::assertNull($v->append($r,$aid,'enemy_add',2,0,0,0,'visible-enemy-002',$outsider));
            self::assertNotNull($v->append($r,$aid,'message_send',2,0,0,0,'visible-msg-00001',body:'Before join'));
            $auth->logout();
            self::assertTrue($auth->login('VisibilityMember','another local passphrase','127.0.0.82'));
            self::assertNull($v->page($r,$aid,'messages'));
            self::assertNotNull($foundation->appendFixture($r,$aid,'fixture_join',0,2,0,'visible-join-0001'));
            self::assertSame([],$v->page($r,$aid,'messages')['items']);
            self::assertNull($v->append($r,$aid,'enemy_remove',2,1,0,1,'visible-wrong-001',$outsider,$enemy['relationship_id']));
            self::assertNotNull($v->append($r,$aid,'message_send',2,1,0,1,'visible-msg-00002',body:'After join'));
            self::assertSame('After join',$v->page($r,$aid,'messages')['items'][0]['body']);
            self::assertSame('fixture_join',$v->page($r,$aid,'notifications')['items'][0]['kind']);
            self::assertNull($v->page($r,$aid,'messages',0,26));
            $auth->logout();
            self::assertTrue($auth->login('VisibilityOutsider','third long local passphrase','127.0.0.83'));
            self::assertNull($v->page($r,$aid,'enemy_list'));self::assertNull($v->page($r,$aid,'notifications'));
            $auth->logout();
            self::assertTrue($auth->login('VisibilityFounder','a long local passphrase','127.0.0.81'));
            try {
                DB::transaction(function () use ($v,$r,$aid,$outsider,$enemy): void {
                    self::assertNotNull($v->append($r,$aid,'enemy_remove',2,1,0,2,'visible-rollback1',$outsider,$enemy['relationship_id']));
                    throw new \RuntimeException('rollback fixture');
                },1);self::fail('Expected rollback');
            } catch (\RuntimeException $e) { self::assertSame('rollback fixture',$e->getMessage()); }
            self::assertCount(1,$v->page($r,$aid,'enemy_list')['items']);
            self::assertNotNull($v->append($r,$aid,'enemy_remove',2,1,0,2,'visible-remove-01',$outsider,$enemy['relationship_id']));
            self::assertSame([],$v->page($r,$aid,'enemy_list')['items']);
            self::assertFalse($v->page($r,$aid,'enemy_history')['items'][0]['active']);
            self::assertNotNull($admin->remove($r,$aid,$member,2,1,0,0,'visible-admin-001'));
            self::assertSame('fixture_remove',$v->page($r,$aid,'notifications')['items'][2]['kind']);
            $auth->logout();
            self::assertTrue($auth->login('VisibilityMember','another local passphrase','127.0.0.82'));
            self::assertNull($v->page($r,$aid,'messages'));self::assertNull($v->page($r,$aid,'enemy_history'));self::assertNull($v->page($r,$aid,'notifications'));
            self::assertEquals($before,DB::table('empires')->where('round_id',$r)->orderBy('id')->get()->toArray());
            $auth->logout();
        } finally { DB::rollBack(); }
    }
}
