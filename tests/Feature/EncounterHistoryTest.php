<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Competition\EncounterService;
use App\Application\Competition\EncounterHistoryService;
use App\Application\Empire\EmpireService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EncounterHistoryTest extends TestCase
{
    public function test_participant_history_and_disabled_counterattack(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $competition=$rules->importSyntheticEncounter();$hash=EncounterFixture::hash();
            self::assertSame($competition,$rules->importSyntheticEncounter());
            self::assertSame($hash,$rules->verifiedEncounter($competition));
            $rounds=new RoundService($rules);$auth=new AuthenticationService();$accounts=new AccountService();
            $a=$accounts->provisionLocal('EncounterActor','a long local passphrase');
            $b=$accounts->provisionLocal('EncounterTarget','another local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $start=$now+5;$round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,false,false,false,false,true);
            self::assertTrue($rounds->advanceSynthetic($round,0));
            self::assertNotNull($rounds->reserveSynthetic($round,(int)$a->id));
            self::assertNotNull($rounds->reserveSynthetic($round,(int)$b->id));
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($round,1));
            $empire=new EmpireService($rules);$actor=$empire->initializeSynthetic($round,(int)$a->id);$target=$empire->initializeSynthetic($round,(int)$b->id);
            self::assertNotNull($actor);self::assertNotNull($target);
            $s=new EncounterService($rules,$auth);$h=new EncounterHistoryService($rules,$auth);
            self::assertNull($h->page($round));
            self::assertNull($s->record($round,$target,0,0,'encounter-request-01','PVP-002',$competition,$hash));
            self::assertTrue($auth->login('EncounterActor','a long local passphrase','127.0.0.15'));
            self::assertNull($s->record($round,$target,0,0,'encounter-request-01','PVP-002',$competition,$hash));
            $rewards=new RewardService($rules,$auth);
            self::assertNotNull($rewards->vote($round,0,'encounter-poll-01','A'));
            self::assertNull($s->record($round,$actor,1,1,'encounter-request-01','PVP-002',$competition,$hash));
            self::assertNull($s->record($round,$target,1,0,'encounter-request-01','PVP-001',$competition,$hash));
            $r=$s->record($round,$target,1,0,'encounter-request-01','PVP-002',$competition,$hash);
            self::assertNotNull($r);self::assertSame(0,$r['turns_charged']);self::assertSame(2,$r['turn_cost_reference']);
            self::assertSame('UNSETTLED',$s->status($round,$r['id']));
            $page=$h->page($round,0,1,'outgoing');
            self::assertNotNull($page);self::assertSame(1,count($page['items']));
            self::assertSame('outgoing',$page['items'][0]['direction']);
            self::assertSame($page['items'][0]['status'],$h->outgoingStatus($round,$r['id']));
            self::assertSame($target,$page['items'][0]['opponent_empire_id']);
            self::assertNull($page['items'][0]['outcome_reference']);self::assertFalse($page['items'][0]['counterattack_allowed']);
            self::assertArrayNotHasKey('request_id',$page['items'][0]);
            self::assertSame([],$h->page($round,0,25,'incoming')['items']);
            self::assertSame([],$h->page($round,$r['id'],25,'all')['items']);
            self::assertNull($h->page($round,0,26));
            self::assertNull($h->counterReference($round,$r['id'],1,0));
            self::assertSame($r,$s->record($round,$target,1,0,'encounter-request-01','PVP-002',$competition,$hash));
            self::assertNull($s->record($round,$target,1,0,'encounter-request-01','PVP-003',$competition,$hash));
            self::assertSame(5,(int)DB::table('empires')->where('id',$actor)->value('turns'));
            self::assertSame(2,DB::table('empire_events')->where('empire_id',$actor)->count());
            self::assertNotNull($rewards->payout($round,1,'encounter-payout-01',40));
            self::assertSame('STALE',$s->status($round,$r['id']));
            self::assertSame('STALE',$h->page($round)['items'][0]['status']);
            try { DB::transaction(fn()=>DB::table('synthetic_encounters')->where('id',$r['id'])->delete(),1);self::fail('Immutable record deleted.'); }
            catch (\Illuminate\Database\QueryException $e) { self::assertNotEmpty($e->getCode()); }
            $auth->logout();
            self::assertTrue($auth->login('EncounterTarget','another local passphrase','127.0.0.16'));
            self::assertNull($s->status($round,$r['id']));
            self::assertNull($h->outgoingStatus($round,$r['id']));
            $incoming=$h->page($round,0,25,'incoming');
            self::assertNotNull($incoming);self::assertSame(1,count($incoming['items']));
            self::assertSame('incoming',$incoming['items'][0]['direction']);
            self::assertSame($actor,$incoming['items'][0]['opponent_empire_id']);
            self::assertSame('STALE',$incoming['items'][0]['status']);
            self::assertNull($h->counterReference($round,$r['id'],0,2)); // Unsettled, even with current revisions.
            self::assertNull($h->counterReference($round,$r['id'],1,2));
            $auth->logout();
            self::assertNull($h->page($round));
            self::assertSame(1,DB::table('synthetic_encounters')->where('round_id',$round)->count());
        } finally { DB::rollBack(); }
    }
}
