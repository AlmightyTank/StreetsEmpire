<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Alliance\AllianceFoundationService;
use App\Application\Empire\EmpireService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AllianceFoundationTest extends TestCase
{
    public function test_fixture_membership_history_is_atomic_and_private(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $accounts=new AccountService();$auth=new AuthenticationService();$rounds=new RoundService($rules);
            $a=$accounts->provisionLocal('AllianceFounder','a long local passphrase');
            $b=$accounts->provisionLocal('AllianceMember','another local passphrase');
            $c=$accounts->provisionLocal('AllianceOutsider','third long local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);self::assertNotNull($c);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;$start=$now+10;
            $r=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,3,saleFixture:true);
            $other=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,3,saleFixture:true);
            foreach ([$r,$other] as $round) {
                self::assertTrue($rounds->advanceSynthetic($round,0));
                foreach ([$a,$b,$c] as $account) { self::assertNotNull($rounds->reserveSynthetic($round,(int)$account->id)); }
            }
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            $empire=new EmpireService($rules);$ids=[];
            foreach ([$r,$other] as $round) {
                self::assertTrue($rounds->advanceSynthetic($round,1));
                foreach ([$a,$b,$c] as $account) {
                    $id=$empire->initializeSynthetic($round,(int)$account->id);self::assertNotNull($id);$ids[$round][]=$id;
                }
            }
            [$founder,$member,$outsider]=$ids[$r];
            $before=DB::table('empires')->whereIn('round_id',[$r,$other])->orderBy('id')->get()->toArray();
            $service=new AllianceFoundationService($rules,$auth);
            self::assertNull($service->appendFixture($r,null,'fixture_create',null,2,0,'alliance-create-01'));
            self::assertTrue($auth->login('AllianceFounder','a long local passphrase','127.0.0.51'));
            self::assertNull($service->appendFixture($r,null,'create',null,2,0,'alliance-create-01'));
            self::assertNull($service->appendFixture($r,null,'fixture_create',null,1,0,'alliance-create-01'));
            self::assertNull($service->appendFixture($r,null,'fixture_create',null,2,1,'alliance-create-01'));
            $created=$service->appendFixture($r,null,'fixture_create',null,2,0,'alliance-create-01');self::assertNotNull($created);
            $alliance=$created['alliance_id'];self::assertSame($created['event_id'],$alliance);self::assertFalse($created['gameplay_allowed']);
            self::assertSame([$founder],$service->view($r,$alliance)['members']);
            self::assertNull($service->appendFixture($r,null,'fixture_create',null,2,0,'alliance-create-02'));
            self::assertNull($service->appendFixture($r,$alliance,'fixture_leave',0,2,0,'alliance-leave-001'));
            self::assertNull($service->appendFixture($other,$alliance,'fixture_join',0,2,0,'alliance-cross-001'));
            self::assertNull($service->view($other,$alliance));
            self::assertNotNull($service->appendFixture($other,null,'fixture_create',null,2,0,'alliance-create-01'));
            self::assertSame(1,DB::table('synthetic_alliance_events')->where('round_id',$r)->count());
            $auth->logout();
            self::assertNull($service->view($r,$alliance));
            self::assertTrue($auth->login('AllianceMember','another local passphrase','127.0.0.52'));
            self::assertNull($service->view($r,$alliance));
            self::assertNull($service->appendFixture($r,$alliance,'fixture_join',1,2,0,'alliance-join-0001'));
            self::assertNotNull($service->appendFixture($r,$alliance,'fixture_join',0,2,0,'alliance-join-0001'));
            $view=$service->view($r,$alliance);self::assertNotNull($view);self::assertSame([$founder,$member],$view['members']);
            self::assertSame(['round_id','alliance_id','founder_empire_id','revision','members','gameplay_allowed'],array_keys($view));
            self::assertFalse($view['gameplay_allowed']);
            self::assertNull($service->appendFixture($r,$alliance,'fixture_join',1,2,0,'alliance-join-0002'));
            try {
                DB::transaction(function () use ($service,$r,$alliance): void {
                    self::assertNotNull($service->appendFixture($r,$alliance,'fixture_leave',1,2,0,'alliance-rollback-1'));
                    throw new \RuntimeException('rollback fixture');
                },1);
                self::fail('Rollback not triggered.');
            } catch (\RuntimeException $e) { self::assertSame('rollback fixture',$e->getMessage()); }
            self::assertSame($view,$service->view($r,$alliance));
            self::assertNotNull($service->appendFixture($r,$alliance,'fixture_leave',1,2,0,'alliance-leave-001'));
            self::assertNull($service->view($r,$alliance));
            self::assertNull($service->appendFixture($r,$alliance,'fixture_join',2,2,0,'alliance-join-0001'));
            self::assertSame(3,DB::table('synthetic_alliance_events')->where('round_id',$r)->count());
            $auth->logout();
            self::assertTrue($auth->login('AllianceOutsider','third long local passphrase','127.0.0.53'));
            self::assertNull($service->view($r,$alliance));
            $second=$service->appendFixture($r,null,'fixture_create',null,2,0,'alliance-create-03');self::assertNotNull($second);
            self::assertNull($service->appendFixture($r,$alliance,'fixture_join',2,2,0,'alliance-join-0003'));
            self::assertSame([$outsider],$service->view($r,$second['alliance_id'])['members']);
            $auth->logout();
            self::assertTrue($auth->login('AllianceMember','another local passphrase','127.0.0.52'));
            self::assertNotNull($service->appendFixture($r,$second['alliance_id'],'fixture_join',0,2,0,'alliance-join-0004'));
            self::assertNull($service->view($r,$alliance));
            self::assertSame([$member,$outsider],$service->view($r,$second['alliance_id'])['members']);
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_events')->where('id',$alliance)->delete());
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_events')->where('id',$alliance)->update(['revision'=>99]));
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_memberships')->where('round_id',$r)->where('empire_id',$member)->delete());
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_events')->insert(['round_id'=>$r,'alliance_id'=>$alliance,'revision'=>3,'round_revision'=>2,'empire_id'=>$member,'empire_revision'=>0,'request_id'=>'alliance-direct-001','kind'=>'fixture_join']));
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_events')->insert(['round_id'=>$other,'alliance_id'=>$alliance,'revision'=>3,'round_revision'=>2,'empire_id'=>$ids[$other][1],'empire_revision'=>0,'request_id'=>'alliance-direct-002','kind'=>'fixture_join']));
            $this->rejectsDb(fn()=>DB::table('synthetic_alliance_events')->insert(['round_id'=>$r,'alliance_id'=>$alliance,'revision'=>3,'round_revision'=>2,'empire_id'=>$member,'empire_revision'=>1,'request_id'=>'alliance-direct-003','kind'=>'fixture_join']));
            self::assertSame(5,DB::table('synthetic_alliance_events')->where('round_id',$r)->count());
            self::assertSame(3,DB::table('synthetic_alliance_memberships')->where('round_id',$r)->count());
            self::assertEquals($before,DB::table('empires')->whereIn('round_id',[$r,$other])->orderBy('id')->get()->toArray());
            $auth->logout();
        } finally { DB::rollBack(); }
    }

    private function rejectsDb(callable $f): void
    {
        try { DB::transaction($f,1);self::fail('Invalid database mutation accepted.'); }
        catch (QueryException $e) { self::assertNotEmpty($e->getCode()); }
    }
}
