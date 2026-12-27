<?php
declare(strict_types=1);
namespace Tests\Concurrency;

use App\Application\Alliance\AllianceFoundationService;
use App\Application\Alliance\InvitationService;
use App\Application\Empire\LedgerReader;
use App\Application\Empire\RewardService;
use App\Application\Identity\LoginBuckets;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use App\Domain\Store\SalePolicy;
use App\Domain\Identity\AccountPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedSchema;
use Tests\TestCase;

/** Real simultaneous requests: every contender is a separate process with its own connection. */
final class ConcurrencyTest extends TestCase
{
    use IsolatedSchema;

    private bool $overlapped=false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchema();
        $this->migrateSchema();
    }

    protected function tearDown(): void
    {
        try { $this->closeSchema(); }
        finally { parent::tearDown(); }
    }

    public function test_simultaneous_logins_succeed_and_limits_stay_exact(): void
    {
        $this->accounts('Racer',8);
        $login=fn(string $name,string $ip,string $password=self::PASSWORD)=>['op'=>'login','args'=>[$name,$password,$ip]];
        // Eight players behind one address.
        for ($trial=0;$trial<3;$trial++) {
            $r=$this->race(array_map(fn($i)=>$login('Racer'.$i,'10.0.0.1'),range(0,7)));
            self::assertSame(array_fill(0,8,true),$r);
        }
        // One player on eight devices.
        $r=$this->race(array_map(fn($i)=>$login('Racer0','10.0.1.'.$i),range(1,8)));
        self::assertSame(array_fill(0,8,true),$r);
        self::assertSame(32,DB::table('account_sessions')->count());
        // Successes never use up the address's allowance.
        $r=$this->race(array_map(fn($i)=>$login('Racer'.$i,'10.0.0.1'),range(0,7)));
        self::assertSame(array_fill(0,8,true),$r);
        $attempts=fn(string $bucket)=>(int)DB::table('account_login_buckets')->where('bucket_key',LoginBuckets::key($bucket))->value('attempts');
        // Parallel guessing from one address cannot exceed the limit or lose a count, and locks out only itself.
        $r=$this->race(array_map(fn($i)=>$login('Racer1','10.0.2.1','a wrong passphrase'),range(1,8)));
        self::assertSame(array_fill(0,8,false),$r);
        self::assertSame(AccountPolicy::PAIR_FAILURE_LIMIT,$attempts('pair:racer1:'.AccountPolicy::network('10.0.2.1')));
        self::assertSame(AccountPolicy::PAIR_FAILURE_LIMIT,$attempts('address:'.AccountPolicy::network('10.0.2.1')));
        self::assertSame([false,true],$this->race([$login('Racer1','10.0.2.1'),$login('Racer1','10.0.3.1')]));
        // Guesses from eight addresses at once are all counted against the account.
        $r=$this->race(array_map(fn($i)=>$login('Racer2','10.0.4.'.$i,'a wrong passphrase'),range(1,8)));
        self::assertSame(array_fill(0,8,false),$r);
        self::assertSame(8,$attempts('account:racer2'));
        self::assertTrue($this->overlapped,'No two contenders ever overlapped; the races prove nothing.');
    }

    public function test_simultaneous_registration_is_unique_and_respects_capacity(): void
    {
        for ($trial=0;$trial<3;$trial++) {
            $r=$this->race(array_map(fn($i)=>['op'=>'register','args'=>[$i%2?"Unique$trial":"UNIQUE$trial",self::PASSWORD,"10.1.$trial.1"]],range(0,5)));
            self::assertEquals(['created'=>1,'taken'=>5],array_count_values($r));
            self::assertSame(1,DB::table('accounts')->where('login_key',"unique$trial")->count());
        }
        // Ten places per address, twelve different names at once: exactly ten get in.
        $r=$this->race(array_map(fn($i)=>['op'=>'register','args'=>["Crowd$i",self::PASSWORD,'10.1.9.1']],range(1,12)));
        self::assertSame(AccountPolicy::ADDRESS_REGISTRATION_LIMIT,array_count_values($r)['created']);
        $ids=$this->accounts('Entrant',8);$rounds=new RoundService(new RulesetStore());$now=$this->clock();
        for ($trial=0;$trial<3;$trial++) {
            $round=$rounds->scheduleSynthetic($now-30,$now+600,$now+600,$now+3600,3);
            self::assertTrue($rounds->advanceSynthetic($round,0));
            // One account asking repeatedly gets a single place.
            $r=$this->race(array_fill(0,6,['op'=>'reserve','args'=>[$round,$ids[0]]]));
            self::assertIsInt($r[0]);self::assertCount(1,array_unique($r));
            // Seven others compete for the last two places.
            $r=$this->race(array_map(fn($id)=>['op'=>'reserve','args'=>[$round,$id]],array_slice($ids,1)));
            self::assertCount(2,array_filter($r));
            self::assertSame(3,DB::table('round_registrations')->where('round_id',$round)->count());
        }
        self::assertTrue($this->overlapped,'No two contenders ever overlapped; the races prove nothing.');
    }

    public function test_simultaneous_store_and_scouting_actions_settle_once(): void
    {
        [$round,[$empire]]=$this->activeRound('Trader',1);
        $this->as('Trader0',fn($auth)=>self::assertNotNull((new RewardService(new RulesetStore(),$auth))->vote($round,0,'race-vote-000001','A')));
        $hash=SalePolicy::catalogHash();
        $job=fn(string $op,string $request,int $revision)=>['op'=>$op,'as'=>'Trader0','args'=>$op==='scout'
            ?[$round,$revision,$request,'ACT-001',1]:[$round,$revision,$request,$hash,'STORE-004','RES-006',1]];
        $tables=['buy'=>'empire_purchase_receipts','sell'=>'empire_sale_receipts','scout'=>'empire_scout_receipts'];
        $receipts=fn()=>array_sum(array_map(fn($t)=>DB::table($t)->where('empire_id',$empire)->count(),$tables));
        $n=0;$races=[];
        foreach (['buy','sell','scout'] as $op) { $races[]=[[$op,$op,$op,$op],false];$races[]=[[$op,$op,$op,$op],true]; }
        for ($i=0;$i<3;$i++) { $races[]=[['buy','sell','scout','buy','sell','scout'],false]; }
        foreach ($races as [$ops,$repeat]) {
            $revision=$this->revision($empire);$before=$receipts();$n++;
            $r=$this->race(array_map(fn($op,$i)=>$job($op,sprintf('race-%06d-%04d',$n,$repeat?0:$i),$revision),$ops,array_keys($ops)));
            self::assertSame($before+1,$receipts(),implode(',',$ops));
            if ($repeat) {
                // The same request sent four times: everyone sees the one receipt.
                self::assertIsArray($r[0]);
                foreach ($r as $other) { self::assertEquals($r[0],$other); }
            } else { self::assertCount(1,array_filter($r)); }
            // Replays the entire history and checks balances and stock against it.
            $this->verifyLedger($round,$empire);
        }
        self::assertTrue($this->overlapped,'No two contenders ever overlapped; the races prove nothing.');
    }

    public function test_simultaneous_invitations_and_removals_settle_once(): void
    {
        [$round,$e]=$this->activeRound('Ally',4);
        $rules=new RulesetStore();
        $create=fn(string $login,string $request)=>$this->as($login,fn($auth)=>(new AllianceFoundationService($rules,$auth))->appendFixture($round,null,'fixture_create',null,2,0,$request)['alliance_id']);
        $a=$create('Ally0','race-create-0001');$b=$create('Ally3','race-create-0002');
        $rev=fn(int $alliance)=>(int)DB::table('synthetic_alliances')->where('alliance_id',$alliance)->value('revision');
        $members=fn(int $alliance)=>DB::table('synthetic_alliance_memberships')->where('alliance_id',$alliance)->orderBy('empire_id')->pluck('empire_id')->map(fn($v)=>(int)$v)->all();
        $issue=function (string $login,int $alliance,int $to,string $request) use ($round,$rules,$rev): int {
            $r=$this->as($login,fn($auth)=>(new InvitationService($rules,$auth))->issue($round,$alliance,$to,2,$rev($alliance),0,0,$request));
            self::assertNotNull($r);return $r['invitation_id'];
        };
        $resolve=fn(string $login,int $invitation,int $alliance,string $action,string $request)=>['op'=>'resolve','as'=>$login,'args'=>[$round,$invitation,$action,0,2,$rev($alliance),0,0,$request]];
        $remove=fn(int $target,string $request)=>['op'=>'remove','as'=>'Ally0','args'=>[$round,$a,$target,2,$rev($a),0,0,$request]];

        for ($t=0;$t<3;$t++) {
            // One pending invitation per player, however often it is sent.
            $r=$this->race(array_map(fn($i)=>['op'=>'issue','as'=>'Ally0','args'=>[$round,$a,$e[1],2,$rev($a),0,0,"race-issue-$t-$i-0"]],range(0,3)));
            self::assertCount(1,array_filter($r));
            $invite=array_values(array_filter($r))[0]['invitation_id'];
            // Accept, reject and cancel at once: one answer wins and membership agrees with it.
            $r=$this->race([$resolve('Ally1',$invite,$a,'accept',"race-answer-$t-01"),$resolve('Ally1',$invite,$a,'reject',"race-answer-$t-02"),
                $resolve('Ally0',$invite,$a,'cancel',"race-answer-$t-03"),$resolve('Ally1',$invite,$a,'accept',"race-answer-$t-04")]);
            self::assertCount(1,array_filter($r));
            $status=array_values(array_filter($r))[0]['status'];
            self::assertSame($status==='accept'?[$e[0],$e[1]]:[$e[0]],$members($a));
            self::assertSame(0,DB::table('synthetic_invitation_pending')->count());
            if ($status!=='accept') {
                $invite=$issue('Ally0',$a,$e[1],"race-again-$t-0000");
                self::assertCount(1,array_filter($this->race([$resolve('Ally1',$invite,$a,'accept',"race-again-$t-0001")])));
            }
            // Removed several times while also leaving: the member goes exactly once.
            $before=$rev($a);
            $r=$this->race([$remove($e[1],"race-remove-$t-01"),$remove($e[1],"race-remove-$t-02"),$remove($e[1],"race-remove-$t-03"),
                ['op'=>'member','as'=>'Ally1','args'=>[$round,$a,'fixture_leave',$before,2,0,"race-leave-$t-0001"]]]);
            self::assertCount(1,array_filter($r));
            self::assertSame($before+1,$rev($a));self::assertSame([$e[0]],$members($a));

            // Invitations from two alliances accepted at once: only one can hold the player.
            $one=$issue('Ally0',$a,$e[2],"race-double-$t-01");$two=$issue('Ally3',$b,$e[2],"race-double-$t-02");
            $r=$this->race([$resolve('Ally2',$one,$a,'accept',"race-double-$t-03"),$resolve('Ally2',$two,$b,'accept',"race-double-$t-04")]);
            self::assertCount(1,array_filter($r));
            self::assertSame(1,DB::table('synthetic_alliance_memberships')->where('empire_id',$e[2])->count());
            [$joined,$lost,$other,$owner]=$r[0]!==null?[$a,$two,$b,'Ally3']:[$b,$one,$a,'Ally0'];
            // Clear up through the normal actions for the next pass.
            $r=$this->race([['op'=>'member','as'=>'Ally2','args'=>[$round,$joined,'fixture_leave',$rev($joined),2,0,"race-tidy-$t-0001"]]]);
            self::assertCount(1,array_filter($r));
            self::assertCount(1,array_filter($this->race([$resolve($owner,$lost,$other,'cancel',"race-tidy-$t-0002")])));
        }
        foreach ($e as $empire) { $this->verifyLedger($round,$empire); }
        self::assertTrue($this->overlapped,'No two contenders ever overlapped; the races prove nothing.');
    }

    private function verifyLedger(int $round,int $empire): void
    {
        $r=DB::table('rounds')->where('id',$round)->selectRaw('rounds.*, extract(epoch from starts_at)::bigint as starts, extract(epoch from ends_at)::bigint as ends')->first();
        DB::transaction(fn()=>LedgerReader::verify($r,DB::table('empires')->where('id',$empire)->first()),1);
    }

    /**
     * Starts every contender, waits until all are connected and signed in, then releases them together.
     * Any exception in a contender fails the test. @return list<mixed> results in job order
     */
    private function race(array $jobs): array
    {
        $workers=[];
        try {
            foreach (array_values($jobs) as $i=>$job) {
                // Setup logins use their own addresses, so they never meet the attempt limit.
                static $address=0;$address++;
                // A malformed request ID would lose for the wrong reason and hide a real race.
                foreach ($job['args'] as $arg) {
                    if (is_string($arg) && str_starts_with($arg,'race-')) { self::assertGreaterThanOrEqual(16,strlen($arg),$arg); }
                }
                $job+=['ip'=>'10.9.'.intdiv($address,250).'.'.($address%250+1)];
                $p=proc_open([PHP_BINARY,__DIR__.'/../Support/race-worker.php',$this->schema,json_encode($job,JSON_THROW_ON_ERROR)],
                    [['pipe','r'],['pipe','w'],STDERR],$pipes);
                self::assertIsResource($p);
                stream_set_timeout($pipes[1],60);
                $workers[$i]=[$p,$pipes];
            }
            foreach ($workers as [$p,$pipes]) { self::assertSame("ready\n",fgets($pipes[1]),'Contender did not start.'); }
            foreach ($workers as [$p,$pipes]) { fwrite($pipes[0],"go\n"); }
            $out=[];
            foreach ($workers as $i=>[$p,$pipes]) {
                $line=fgets($pipes[1]);
                self::assertIsString($line,'Contender gave no result.');
                $out[$i]=json_decode($line,true,64,JSON_THROW_ON_ERROR);
                self::assertNull($out[$i]['error'],$jobs[$i]['op'].': '.$out[$i]['error']);
            }
        } finally {
            foreach ($workers as [$p,$pipes]) { fclose($pipes[0]);fclose($pipes[1]);proc_terminate($p);proc_close($p); }
        }
        $spans=array_map(fn($o)=>[$o['from'],$o['to']],$out);sort($spans);
        for ($i=1;$i<count($spans);$i++) { if ($spans[$i][0]<$spans[$i-1][1]) { $this->overlapped=true; } }
        return array_column($out,'value');
    }
}
