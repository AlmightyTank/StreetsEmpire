<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Competition\EncounterService;
use App\Application\Competition\SkirmishService;
use App\Application\Empire\EmpireService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use App\Domain\Competition\SkirmishFixture;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SkirmishFoundationTest extends TestCase
{
    public function test_nonplayable_overlay_and_settlement_denials(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $resolution=$rules->importSyntheticSkirmish();$hash=SkirmishFixture::hash();
            self::assertSame($resolution,$rules->importSyntheticSkirmish());
            self::assertSame($hash,$rules->verifiedSkirmish($resolution));
            try { $rules->verifiedSynthetic($resolution);self::fail('Resolution overlay must not schedule a round.'); }
            catch (\LogicException $e) { self::assertNotEmpty($e->getMessage()); }
            $competition=$rules->importSyntheticEncounter();$ch=EncounterFixture::hash();
            $rounds=new RoundService($rules);$auth=new AuthenticationService();$accounts=new AccountService();
            $a=$accounts->provisionLocal('SkirmishActor','a long local passphrase');
            $b=$accounts->provisionLocal('SkirmishTarget','another local passphrase');
            self::assertNotNull($a);self::assertNotNull($b);
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $start=$now+5;
            $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,2,false,false,false,false,false,false,false,false,true);
            self::assertTrue($rounds->advanceSynthetic($round,0));
            foreach ([$a,$b] as $account) { self::assertNotNull($rounds->reserveSynthetic($round,(int)$account->id)); }
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($round,1));
            $empire=new EmpireService($rules);
            $actor=$empire->initializeSynthetic($round,(int)$a->id);
            $target=$empire->initializeSynthetic($round,(int)$b->id);
            self::assertNotNull($actor);self::assertNotNull($target);
            $s=new SkirmishService($rules,$auth);
            self::assertNull($s->settle($round,1,0,0,$resolution,$hash));
            self::assertTrue($auth->login('SkirmishActor','a long local passphrase','127.0.0.18'));
            self::assertNotNull((new RewardService($rules,$auth))->vote($round,0,'skirmish-poll-001','A'));
            $enc=new EncounterService($rules,$auth);
            self::assertNull($enc->record($round,$target,1,0,'skirmish-denied-01','PVP-001',$competition,$ch));
            $q=$enc->record($round,$target,1,0,'skirmish-denied-02','PVP-002',$competition,$ch);
            self::assertNotNull($q);
            self::assertNull($s->settle($round,$q['id'],1,0,$resolution,$hash));
            self::assertNull($s->settle($round,$q['id'],1,0,$competition,$hash));
            self::assertNull($s->settle($round,$q['id'],1,0,$resolution,str_repeat('0',64)));
            self::assertSame('UNSETTLED',$enc->status($round,$q['id']));
            // Even a direct insert cannot downgrade a newly created outcome to the legacy format.
            $before=DB::table('empire_events')->where('round_id',$round)->where('empire_id',$actor)->where('revision',1)->first();
            try {
                DB::transaction(fn()=>DB::table('empire_skirmish_receipts')->insert([
                    'round_id'=>$round,'empire_id'=>$actor,'event_id'=>$before->id,'encounter_id'=>$q['id'],
                    'target_empire_id'=>$target,'target_revision'=>0,'requested_revision'=>1,'result_revision'=>2,
                    'occurred_epoch'=>$q['occurred_epoch'],'resolution_ruleset_id'=>$resolution,'resolution_hash'=>$hash,
                    'outcome'=>'TEST_NO_EFFECT','turn_cost'=>2,'turn_before'=>5,'turn_after'=>3,
                    'participation_version'=>0,'participation_payload'=>null,
                ]),1);
                self::fail('Legacy downgrade accepted.');
            } catch (\Illuminate\Database\QueryException $e) {
                self::assertStringContainsString('New synthetic settlement requires participation snapshot',$e->getMessage());
            }
            self::assertSame(5,(int)DB::table('empires')->where('id',$actor)->value('turns'));
            self::assertSame(0,DB::table('empire_skirmish_receipts')->where('round_id',$round)->count());
            self::assertSame(2,DB::table('empire_events')->where('empire_id',$actor)->count());
            $auth->logout();
            self::assertTrue($auth->login('SkirmishTarget','another local passphrase','127.0.0.19'));
            self::assertNull($s->settle($round,$q['id'],1,0,$resolution,$hash));
            self::assertNull($enc->status($round,$q['id']));
        } finally { DB::rollBack(); }
    }
}
