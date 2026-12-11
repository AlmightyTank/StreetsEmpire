<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Competition\EncounterService;
use App\Application\Competition\OpponentDiscoveryService;
use App\Application\Empire\EmpireService;
use App\Application\Empire\RewardService;
use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Competition\EncounterFixture;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OpponentDiscoveryTest extends TestCase
{
    public function test_candidate_isolation_pagination_and_shared_preflight(): void
    {
        $rules=new RulesetStore();$rules->requireTestDatabase();
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        try {
            $competition=$rules->importSyntheticEncounter();$hash=EncounterFixture::hash();
            $rounds=new RoundService($rules);$auth=new AuthenticationService();$accounts=new AccountService();
            $a=$accounts->provisionLocal('DiscoveryActor','a long local passphrase');
            $b=$accounts->provisionLocal('DiscoveryTarget','another local passphrase');
            $c=$accounts->provisionLocal('DiscoveryThird','third local passphrase');
            $d=$accounts->provisionLocal('DiscoveryOther','fourth local passphrase');
            foreach ([$a,$b,$c,$d] as $account) { self::assertNotNull($account); }
            $now=(int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
            $start=$now+5;
            $round=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,4,false,false,false,false,false,false,false,false,true);
            $other=$rounds->scheduleSynthetic($now-30,$start,$start,$start+3600,4,false,false,false,false,false,false,false,false,true);
            self::assertTrue($rounds->advanceSynthetic($round,0));self::assertTrue($rounds->advanceSynthetic($other,0));
            foreach ([$a,$b,$c] as $account) { self::assertNotNull($rounds->reserveSynthetic($round,(int)$account->id)); }
            self::assertNotNull($rounds->reserveSynthetic($other,(int)$d->id));
            DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$start]);
            self::assertTrue($rounds->advanceSynthetic($round,1));self::assertTrue($rounds->advanceSynthetic($other,1));
            $empire=new EmpireService($rules);
            $actor=$empire->initializeSynthetic($round,(int)$a->id);$target=$empire->initializeSynthetic($round,(int)$b->id);
            $third=$empire->initializeSynthetic($round,(int)$c->id);$outside=$empire->initializeSynthetic($other,(int)$d->id);
            foreach ([$actor,$target,$third,$outside] as $id) { self::assertNotNull($id); }
            $s=new OpponentDiscoveryService($rules,$auth);$enc=new EncounterService($rules,$auth);
            $request='discovery-request-01';
            self::assertNull($s->page($round,0,$competition,$hash));
            self::assertTrue($auth->login('DiscoveryActor','a long local passphrase','127.0.0.17'));
            self::assertNull($s->page($other,0,$competition,$hash));
            self::assertNull($s->page($round,0,$competition,$hash,0,26));
            self::assertNull($s->page($round,0,$competition,str_repeat('0',64)));
            self::assertNull($s->check($round,$target,0,0,$request,'PVP-002',$competition,$hash));
            self::assertNotNull((new RewardService($rules,$auth))->vote($round,0,'discovery-poll-01','A'));
            self::assertNull($s->page($round,0,$competition,$hash));
            $first=$s->page($round,1,$competition,$hash,0,1);
            self::assertNotNull($first);self::assertSame([['empire_id'=>$target,'revision'=>0]],$first['items']);
            self::assertSame($target,$first['next_after']);self::assertFalse($first['settlement_allowed']);
            $second=$s->page($round,1,$competition,$hash,$first['next_after'],1);
            self::assertSame([['empire_id'=>$third,'revision'=>0]],$second['items']);self::assertNull($second['next_after']);
            foreach ([$actor,$outside] as $id) { self::assertNull($s->check($round,$id,1,0,$request,'PVP-002',$competition,$hash)); }
            self::assertNull($s->check($round,$target,1,0,$request,'PVP-001',$competition,$hash));
            self::assertNull($s->check($round,$target,1,1,$request,'PVP-002',$competition,$hash));
            $preview=$s->check($round,$target,1,0,$request,'PVP-002',$competition,$hash);
            self::assertNotNull($preview);self::assertTrue($preview['synthetic_preflight']);self::assertFalse($preview['settlement_allowed']);
            self::assertSame(0,DB::table('synthetic_encounters')->where('round_id',$round)->count());
            $record=$enc->record($round,$target,1,0,$request,'PVP-002',$competition,$hash);
            self::assertNotNull($record);self::assertSame($record,$enc->record($round,$target,1,0,$request,'PVP-002',$competition,$hash));
            self::assertNull($s->check($round,$target,1,0,$request,'PVP-002',$competition,$hash));
            self::assertTrue($accounts->revokeLocal((int)$c->id,true));
            self::assertSame([['empire_id'=>$target,'revision'=>0]],$s->page($round,1,$competition,$hash)['items']);
            self::assertNull($s->check($round,$third,1,0,'discovery-request-02','PVP-002',$competition,$hash));
            self::assertNull($enc->record($round,$third,1,0,'discovery-request-02','PVP-002',$competition,$hash));
            self::assertSame(5,(int)DB::table('empires')->where('id',$actor)->value('turns'));
            self::assertSame(2,DB::table('empire_events')->where('empire_id',$actor)->count());
            self::assertSame(1,DB::table('synthetic_encounters')->where('round_id',$round)->count());
            $auth->logout();
            self::assertNull($s->page($round,1,$competition,$hash));
        } finally { DB::rollBack(); }
    }
}
