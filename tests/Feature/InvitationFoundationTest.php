<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\InvitationService;
use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InvitationFoundationTest extends TestCase
{
    public function test_private_invitation_lifecycle_and_atomic_membership(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $accounts=new AccountService();$auth=new AuthenticationService();$rounds=new RoundService($rules);
            $a=$accounts->provisionLocal('InviteFounder','a long local passphrase');
            $b=$accounts->provisionLocal('InviteRecipient','another local passphrase');
            $c=$accounts->provisionLocal('InviteOutsider','third long local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);self::assertNotNull($c);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;$start=$now+10;
            $r=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,3,saleFixture:true);
            self::assertTrue($rounds->advanceSynthetic($r,0));
            foreach ([$a,$b,$c] as $account) { self::assertNotNull($rounds->reserveSynthetic($r,(int)$account->id)); }
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($r,1));
            $empires=new EmpireService($rules);$ids=[];
            foreach ([$a,$b,$c] as $account) { $id=$empires->initializeSynthetic($r,(int)$account->id);self::assertNotNull($id);$ids[]=$id; }
            [$founder,$recipient,$outsider]=$ids;
            $alliance=new AllianceFoundationService($rules,$auth);$inv=new InvitationService($rules,$auth);
            self::assertTrue($auth->login('InviteFounder','a long local passphrase','127.0.0.61'));
            $created=$alliance->appendFixture($r,null,'fixture_create',null,2,0,'invite-alliance-01');self::assertNotNull($created);$aid=$created['alliance_id'];
            $issued=$inv->issue($r,$aid,$recipient,2,0,0,0,'invite-issue-0001');self::assertNotNull($issued);$iid=$issued['invitation_id'];
            self::assertNull($inv->issue($r,$aid,$recipient,2,0,0,0,'invite-issue-0002'));
            self::assertNull($inv->resolve($r,$iid,'accept',0,2,0,0,0,'invite-wrong-0001'));
            $auth->logout();
            self::assertTrue($auth->login('InviteOutsider','third long local passphrase','127.0.0.63'));
            self::assertNull($inv->view($r,$iid));self::assertSame([],$inv->page($r)['items']);
            self::assertNull($inv->resolve($r,$iid,'accept',0,2,0,0,0,'invite-wrong-0002'));
            $auth->logout();
            self::assertTrue($auth->login('InviteRecipient','another local passphrase','127.0.0.62'));
            self::assertSame($issued,$inv->view($r,$iid));self::assertNull($alliance->view($r,$aid));
            self::assertNull($inv->resolve($r,$iid,'accept',0,2,1,0,0,'invite-stale-0001'));
            try {
                DB::transaction(function () use ($inv,$r,$iid): void {
                    self::assertNotNull($inv->resolve($r,$iid,'accept',0,2,0,0,0,'invite-rollback-1'));
                    throw new \RuntimeException('rollback fixture');
                },1);self::fail('Expected rollback');
            } catch (\RuntimeException $e) { self::assertSame('rollback fixture',$e->getMessage()); }
            self::assertSame($issued,$inv->view($r,$iid));self::assertNull($alliance->view($r,$aid));
            $accepted=$inv->resolve($r,$iid,'accept',0,2,0,0,0,'invite-accept-001');self::assertNotNull($accepted);
            self::assertSame('accept',$accepted['status']);self::assertFalse($accepted['gameplay_allowed']);
            self::assertSame([$founder,$recipient],$alliance->view($r,$aid)['members']);
            self::assertNull($inv->resolve($r,$iid,'accept',0,2,1,0,0,'invite-replay-001'));
            self::assertNotNull($alliance->appendFixture($r,$aid,'fixture_leave',1,2,0,'invite-leave-0001'));
            self::assertNull($alliance->view($r,$aid));self::assertSame($accepted,$inv->view($r,$iid));
            $auth->logout();
            self::assertTrue($auth->login('InviteFounder','a long local passphrase','127.0.0.61'));
            $cancel=$inv->issue($r,$aid,$recipient,2,2,0,0,'invite-issue-0003');self::assertNotNull($cancel);
            self::assertNotNull($inv->resolve($r,$cancel['invitation_id'],'cancel',0,2,2,0,0,'invite-cancel-001'));
            $reject=$inv->issue($r,$aid,$recipient,2,2,0,0,'invite-issue-0004');self::assertNotNull($reject);
            $auth->logout();
            self::assertTrue($auth->login('InviteRecipient','another local passphrase','127.0.0.62'));
            self::assertNotNull($inv->resolve($r,$reject['invitation_id'],'reject',0,2,2,0,0,'invite-reject-001'));
            self::assertSame(3,DB::table('synthetic_alliance_events')->where('round_id',$r)->count());
            self::assertSame(6,DB::table('synthetic_invitation_events')->where('round_id',$r)->count());
            self::assertSame(0,DB::table('synthetic_invitation_pending')->where('round_id',$r)->count());
            self::assertSame(1,count($inv->page($r,0,1)['items']));
            $auth->logout();self::assertNull($inv->view($r,$iid));
        } finally { DB::rollBack(); }
    }
}
