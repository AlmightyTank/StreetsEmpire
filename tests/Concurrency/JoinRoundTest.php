<?php
declare(strict_types=1);
namespace Tests\Concurrency;

use App\Application\Rounds\JoinService;
use App\Application\Rounds\LiveRoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Browser;
use Tests\Support\IsolatedSchema;
use Tests\Support\Races;
use Tests\TestCase;

final class JoinRoundTest extends TestCase
{
    use IsolatedSchema, Browser, Races;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchema();
        $this->migrateSchema();
        $this->app->instance('env','local');
    }

    protected function tearDown(): void
    {
        try { $this->closeSchema(); }
        finally { parent::tearDown(); }
    }

    public function test_player_joins_from_the_browser_and_sees_starting_resources(): void
    {
        $this->accounts('Player',2);$this->signIn('Player0');
        $this->page('get','/headquarters')->assertRedirect('/account');
        $this->page('get','/account')->assertOk()->assertSee('No round is scheduled.');
        $now=$this->clock();$id=$this->round($now-1,$now+7200,$now+90000);
        $this->page('get','/account')->assertSee('Join this round')->assertSee('0 of 10')->assertSee('Not started');
        // Tokenless, missing, wrong and malformed requests change nothing.
        $this->page('post','/join',['round'=>$id])->assertStatus(419);
        foreach ([[],['round'=>$id+1],['round'=>'x'],['round'=>[$id]],['round'=>-1]] as $bad) {
            $this->send('/join',$bad+['name'=>'Night Owls'],'/account')->assertRedirect('/account');
            $this->page('get','/account')->assertSee('This round is not open for joining.');
        }
        self::assertSame(0,DB::table('round_registrations')->count()+DB::table('empires')->count());
        // Extra fields a cheater might add are ignored.
        $this->send('/join',['round'=>$id,'name'=>'Night Owls','account_id'=>2,'cash_cents'=>999999999,'turns'=>9999],'/account')->assertRedirect('/headquarters');
        $this->page('get','/headquarters')->assertOk()->assertSee('Your empire is ready.')->assertSee('Night Owls')->assertSee('$5,000.00')->assertSee('200 of 200')
            ->assertSee('Starts '.gmdate('j M Y, H:i',$now+7200))->assertSee('Basic supplies')->assertDontSee('(+2 at');
        $this->page('get','/account')->assertSee('You are in this round.')->assertSee('1 of 10')->assertDontSee('Join this round');
        $this->send('/join',['round'=>$id,'name'=>'Second Try'],'/account')->assertRedirect('/headquarters');
        self::assertSame(1,DB::table('empires')->count());
        self::assertSame(['Player0'],DB::table('empires')->join('accounts','accounts.id','=','account_id')->pluck('display_name')->all());
        self::assertSame($now+7200,(int)DB::table('empires')->value('turn_boundary'));
        // Another player has no empire and never sees this one.
        $this->send('/logout',[],'/account');
        $this->page('post','/join',['round'=>$id])->assertStatus(419);
        $this->page('get','/headquarters')->assertRedirect('/login');
        $this->signIn('Player1');
        $this->page('get','/headquarters')->assertRedirect('/account');
    }

    public function test_late_joiner_gets_a_full_start_but_no_extra_turns(): void
    {
        // Ticks every 60 seconds with room to earn, so any turns handed out for time already passed would show.
        $rules=$this->variant('SE-LIVE-9001',fn($m)=>[$m->ordinaryTurns->intervalSeconds=60,$m->ordinaryTurns->grant=3,$m->initial->turns=50,$m->initial->cashCents=123456,$m->initial->stock->{'RES-008'}=7]);
        [$early,$late]=$this->accounts('Timer',2);
        $now=$this->clock();$start=$now+2;$id=$this->round($now-1,$start,$now+90000,$rules);
        self::assertSame('joined',$this->join($id,$early));
        $this->wait($start);(new LiveRoundService(new RulesetStore()))->advanceDue();
        self::assertSame('ACTIVE',DB::table('rounds')->value('state'));
        self::assertSame('joined',$this->join($id,$late));
        self::assertSame([$start,$start],DB::table('empires')->orderBy('id')->pluck('turn_boundary')->map(fn($b)=>(int)$b)->all());
        self::assertSame([50,50],DB::table('empires')->pluck('turns')->all());
        $this->signIn('Timer1');
        $this->page('get','/headquarters')->assertSee('$1,234.56')->assertSee('50 of 200')->assertSee('(+3 at '.gmdate('H:i',$start+60).')')->assertSeeInOrder(['Medicine','7']);
        // Long after the start, the database itself insists on the latest tick.
        DB::unprepared("ALTER TABLE rounds DISABLE TRIGGER rounds_guard; UPDATE rounds SET registration_opens_at=registration_opens_at-interval '1 hour',starts_at=starts_at-interval '1 hour'; ALTER TABLE rounds ENABLE TRIGGER rounds_guard;");
        [$later]=$this->accounts('Later',1);
        self::assertSame('joined',$this->join($id,$later));
        $boundary=(int)DB::table('empires')->where('account_id',$later)->value('turn_boundary');
        self::assertGreaterThan($this->clock()-65,$boundary);
        self::assertSame(0,($boundary-$start)%60);
    }

    public function test_joining_respects_closing_time_capacity_and_suspension(): void
    {
        $a=$this->accounts('Edge',4);$now=$this->clock();
        $id=$this->round($now-1,$now+600,$now+900,capacity:2,closes:$now+4);
        DB::table('accounts')->where('id',$a[3])->update(['status'=>'suspended']);
        self::assertSame(['closed','joined','joined','full','already'],array_map(fn($x)=>$this->join($id,$x),[$a[3],$a[0],$a[1],$a[2],$a[0]]));
        $this->wait($now+4);
        self::assertSame(['closed','already'],array_map(fn($x)=>$this->join($id,$x),[$a[2],$a[0]]));
        self::assertSame([2,2],[DB::table('round_registrations')->count(),DB::table('empires')->count()]);
        $this->signIn('Edge2');
        $this->page('get','/account')->assertSee('This round is not open for joining.')->assertDontSee('Join this round');
    }

    public function test_simultaneous_joins_create_one_empire_each_and_never_exceed_capacity(): void
    {
        $a=$this->accounts('Rush',13);$now=$this->clock();$id=$this->round($now-1,$now+600,$now+900,capacity:6);
        $join=fn(int $x)=>['op'=>'join','args'=>[$id,$x,"Rush $x"]];
        // One player pressing the button eight times at once.
        self::assertEquals(['joined'=>1,'already'=>7],array_count_values($this->race(array_fill(0,8,$join($a[0])))));
        // Twelve players for the last five places.
        self::assertEquals(['joined'=>5,'full'=>7],array_count_values($this->race(array_map($join,array_slice($a,1)))));
        self::assertTrue($this->overlapped,'The requests did not overlap, so nothing was tested.');
        self::assertSame([6,6,66,6,78],array_map(fn($t)=>DB::table($t)->count(),['round_registrations','empires','empire_inventory','empire_events','empire_asset_deltas']));
    }

    public function test_database_refuses_empires_that_differ_from_the_rules(): void
    {
        $a=$this->accounts('Forger',2);$now=$this->clock();$id=$this->round($now-1,$now+600,$now+900);
        self::assertSame('joined',$this->join($id,$a[0]));
        $good=(array)DB::table('empires')->first();unset($good['id'],$good['name_key']);$good['account_id']=$a[1];$good['name']='Forged';
        DB::table('round_registrations')->insert(['round_id'=>$id,'account_id'=>$a[1]]);
        foreach (['cash_cents'=>500001,'turns'=>201,'payout_percent'=>0,'crew_morale'=>99,'revision'=>1] as $field=>$value) {
            $this->refused('differ from the round rules',fn()=>DB::table('empires')->insert([$field=>$value]+$good));
        }
        $this->refused('Invalid first turn boundary',fn()=>DB::table('empires')->insert(['turn_boundary'=>$now-600]+$good));
        $this->refused('Incomplete live empire',fn()=>DB::table('empires')->insert($good));
        $this->refused('differ from the round rules',function () use ($good,$id) {
            $e=DB::table('empires')->insertGetId($good);
            DB::table('empire_inventory')->insert(['round_id'=>$id,'empire_id'=>$e,'resource_id'=>'RES-003','quantity'=>2]);
        });
        self::assertSame(1,DB::table('empires')->count());
        // Nothing may change an existing live empire until actions are built.
        $this->refused('actions are not enabled',fn()=>DB::table('empires')->update(['cash_cents'=>1,'revision'=>1]));
        $this->refused('receipt required',fn()=>DB::table('empire_inventory')->update(['quantity'=>50]));
        $e=(int)DB::table('empires')->value('id');
        $this->refused('actions are not enabled',fn()=>DB::table('empire_events')->insert(['round_id'=>$id,'empire_id'=>$e,'revision'=>1,'kind'=>'scout','occurred_epoch'=>$now,'boundary_before'=>$now,'boundary_after'=>$now,'intervals'=>0,'discarded_turns'=>0]));
        foreach (['empires'=>'deletion disabled','empire_inventory'=>'Inventory mutation denied','empire_asset_deltas'=>'Immutable','round_registrations'=>'Immutable'] as $table=>$message) {
            $this->refused($message,fn()=>DB::table($table)->delete());
        }
    }

    public function test_finished_round_with_players_does_not_block_the_next_one(): void
    {
        [$a]=$this->accounts('Veteran',1);$now=$this->clock();$rounds=new LiveRoundService(new RulesetStore());
        $first=$this->round($now-1,$now+2,$now+4);
        self::assertSame('joined',$this->join($first,$a));
        $this->signIn('Veteran0');
        // The scheduler was off for the whole round, and still catches up.
        $this->wait($now+4);self::assertSame(2,$rounds->advanceDue());
        self::assertSame('CLOSING',DB::table('rounds')->value('state'));
        $this->page('get','/headquarters')->assertOk()->assertSee('Ended')->assertDontSee('(+2 at');
        $this->page('get','/account')->assertSee('Ended')->assertDontSee('Join this round');
        $now=$this->clock();$second=$this->round($now-1,$now+600,$now+900);
        self::assertSame($second,(int)$rounds->current()->id);
        self::assertSame('joined',$this->join($second,$a));
        self::assertSame(2,DB::table('empires')->where('account_id',$a)->count());
        self::assertSame('closed',$this->join($first,$this->accounts('Tardy',1)[0]));
    }

    public function test_approved_rules_can_be_published_in_production(): void
    {
        $this->app->instance('env','production');
        self::assertGreaterThan(0,(new RulesetStore())->publishLive($this->approved()));
    }

    private function join(int $round,int $account): string { return (new JoinService(new RulesetStore()))->join($round,$account,"Empire $account"); }

    private function approved(): string { return file_get_contents(base_path('rules/live/SE-LIVE-0002.json')); }

    private function variant(string $revision,\Closure $change): string
    {
        $m=json_decode($this->approved());$m->revision=$revision;$change($m);
        return json_encode($m,JSON_THROW_ON_ERROR);
    }

    private function round(int $opens,int $starts,int $ends,?string $rules=null,int $capacity=10,?int $closes=null): int
    {
        $s=new LiveRoundService(new RulesetStore());
        $id=$s->schedule($rules??$this->approved(),$opens,$starts,$ends,$capacity,$closes);
        self::assertSame(1,$s->advanceDue());
        return $id;
    }

    private function signIn(string $name): void
    {
        $this->send('/login',['name'=>$name,'password'=>self::PASSWORD])->assertRedirect('/headquarters');
    }

    private function wait(int $until): void
    {
        DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$until]);
    }

    private function refused(string $message,\Closure $write): void
    {
        try { DB::transaction($write); }
        catch (QueryException|\PDOException $e) { self::assertStringContainsString($message,$e->getMessage());return; }
        self::fail("Accepted: $message");
    }
}
