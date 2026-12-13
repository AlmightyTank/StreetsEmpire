<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Alliance\AdministrationService;
use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\InvitationService;
use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdministrationFoundationTest extends TestCase
{
    public function test_founder_removal_and_private_history(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $accounts=new AccountService();$auth=new AuthenticationService();$rounds=new RoundService($rules);
            $a=$accounts->provisionLocal('RemovalFounder','a long local passphrase');
            $b=$accounts->provisionLocal('RemovalMember','another local passphrase');
            $c=$accounts->provisionLocal('RemovalOutsider','third long local passphrase');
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
            $foundation=new AllianceFoundationService($rules,$auth);$inv=new InvitationService($rules,$auth);$admin=new AdministrationService($rules,$auth);
            self::assertTrue($auth->login('RemovalFounder','a long local passphrase','127.0.0.71'));
            $created=$foundation->appendFixture($r,null,'fixture_create',null,2,0,'admin-create-001');self::assertNotNull($created);$aid=$created['alliance_id'];
            self::assertSame('founder',$admin->role($r,$aid));
            self::assertNull($foundation->appendFixture($r,$aid,'fixture_remove',0,2,0,'admin-direct-001'));
            $issued=$inv->issue($r,$aid,$member,2,0,0,0,'admin-invite-001');self::assertNotNull($issued);
            $auth->logout();self::assertNull($admin->role($r,$aid));
            self::assertTrue($auth->login('RemovalMember','another local passphrase','127.0.0.72'));
            $accepted=$inv->resolve($r,$issued['invitation_id'],'accept',0,2,0,0,0,'admin-accept-001');self::assertNotNull($accepted);
            self::assertStringStartsWith('invite-accept-event-',DB::table('synthetic_alliance_events')->where('id',$accepted['join_event_id'])->value('request_id'));
            self::assertSame('member',$admin->role($r,$aid));
            self::assertNull($admin->remove($r,$aid,$founder,2,1,0,0,'admin-wrong-0001'));
            self::assertNull($inv->issue($r,$aid,$outsider,2,1,0,0,'admin-wrong-0002'));
            $auth->logout();
            self::assertTrue($auth->login('RemovalFounder','a long local passphrase','127.0.0.71'));
            self::assertNull($admin->remove($r,$aid,$founder,2,1,0,0,'admin-self-00001'));
            self::assertNull($admin->remove($r,$aid,$member,2,0,0,0,'admin-stale-0001'));
            self::assertNull($admin->remove($r,$aid,$member,2,1,0,1,'admin-stale-0002'));
            self::assertNull($admin->remove($r,$aid,$outsider,2,1,0,0,'admin-wrong-0003'));
            try {
                DB::transaction(function () use ($admin,$r,$aid,$member): void {
                    self::assertNotNull($admin->remove($r,$aid,$member,2,1,0,0,'admin-rollback-1'));
                    throw new \RuntimeException('rollback fixture');
                },1);self::fail('Expected rollback');
            } catch (\RuntimeException $e) { self::assertSame('rollback fixture',$e->getMessage()); }
            self::assertSame([$founder,$member],$foundation->view($r,$aid)['members']);
            $removed=$admin->remove($r,$aid,$member,2,1,0,0,'admin-remove-001');self::assertNotNull($removed);self::assertFalse($removed['gameplay_allowed']);
            self::assertSame([$founder],$foundation->view($r,$aid)['members']);
            self::assertNull($admin->remove($r,$aid,$member,2,2,0,0,'admin-remove-001'));
            self::assertSame(1,DB::table('synthetic_administration_events')->where('round_id',$r)->count());
            self::assertSame(3,DB::table('synthetic_alliance_events')->where('round_id',$r)->count());
            $auth->logout();
            self::assertTrue($auth->login('RemovalMember','another local passphrase','127.0.0.72'));
            self::assertNull($foundation->view($r,$aid));self::assertNull($admin->role($r,$aid));
            self::assertSame($removed,$admin->view($r,$removed['id']));self::assertSame($accepted,$inv->view($r,$issued['invitation_id']));
            self::assertSame([$removed],$admin->page($r)['items']);
            $auth->logout();
            self::assertTrue($auth->login('RemovalOutsider','third long local passphrase','127.0.0.73'));
            self::assertNull($admin->view($r,$removed['id']));self::assertSame([],$admin->page($r)['items']);
            self::assertEquals($before,DB::table('empires')->where('round_id',$r)->orderBy('id')->get()->toArray());
            $auth->logout();
        } finally { DB::rollBack(); }
    }
}
