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

final class CharacterChoiceTest extends TestCase
{
    use IsolatedSchema, Browser, Races;

    private int $round;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchema();
        $this->migrateSchema();
        $this->app->instance('env','local');
        $s=new LiveRoundService(new RulesetStore());$now=$this->clock();
        $this->round=$s->schedule(file_get_contents(base_path('rules/live/SE-LIVE-0003.json')),$now-1,$now+600,$now+3600,50);
        $s->advanceDue();
    }

    protected function tearDown(): void
    {
        try { $this->closeSchema(); }
        finally { parent::tearDown(); }
    }

    public function test_player_sees_every_effect_then_chooses_a_name_and_type(): void
    {
        $this->accounts('Chooser',2);
        $this->page('get','/join')->assertRedirect('/login');
        $this->signIn('Chooser0');
        $this->page('get','/account')->assertSee('Join this round');
        $page=$this->page('get','/join')->assertOk()->assertSeeInOrder(['Hustler','Income +8%','Attack −8%','Defence −8%','Bruiser','Attack +15%','Income −4%','Warden','Organizer','Shadow','Kingpin']);
        self::assertSame(6,substr_count($page->getContent(),'type="radio"'));
        $try=fn(array $data)=>$this->send('/join',$data+['round'=>$this->round],'/join')->assertRedirect('/join');
        $try(['name'=>'Night Owls']);$this->page('get','/join')->assertSee('Choose a type')->assertSee('value="Night Owls"',false);
        foreach (['TYPE-07','',"\0x",['TYPE-01'],'Hustler'] as $type) { $try(['name'=>'Night Owls','type'=>$type]);$this->page('get','/join')->assertSee('Choose a type'); }
        foreach (['x','<script>x</script>','The Admin',['a']] as $name) {
            $try(['name'=>$name,'type'=>'TYPE-05']);
            $this->page('get','/join')->assertSee('not allowed')->assertDontSee('<script>',false)->assertSee('value="TYPE-05" required checked',false);
        }
        self::assertSame(0,DB::table('round_registrations')->count()+DB::table('empires')->count());
        $this->send('/join',['round'=>$this->round,'name'=>" Night  Owls ",'type'=>'TYPE-05'],'/join')->assertRedirect('/headquarters');
        $this->page('get','/headquarters')->assertSee('Night Owls')->assertSeeInOrder(['Shadow','Spying +25%','Recruiting −5%','Attack −8%']);
        $this->page('get','/join')->assertRedirect('/headquarters');
        // Trying again with another choice changes nothing.
        $this->send('/join',['round'=>$this->round,'name'=>'Other','type'=>'TYPE-01'],'/account')->assertRedirect('/headquarters');
        self::assertSame([['Night Owls','nightowls','TYPE-05']],DB::table('empires')->get()->map(fn($e)=>[$e->name,$e->name_key,$e->character_type])->all());
        $this->send('/logout',[],'/account');$this->signIn('Chooser1');
        $this->send('/join',['round'=>$this->round,'name'=>"NIGHT-OWL'S",'type'=>'TYPE-01'],'/join')->assertRedirect('/join');
        $this->page('get','/join')->assertSee('Another empire in this round has that name');
    }

    public function test_simultaneous_players_cannot_take_one_name(): void
    {
        $a=$this->accounts('Rival',8);
        $r=$this->race(array_map(fn($i)=>['op'=>'join','args'=>[$this->round,$a[$i],$i%2?'Night Owls':'night-owls','TYPE-01']],range(0,7)));
        self::assertEquals(['joined'=>1,'taken'=>7],array_count_values($r));
        self::assertTrue($this->overlapped,'The requests did not overlap, so nothing was tested.');
        self::assertSame(1,DB::table('round_registrations')->count());
    }

    public function test_database_keeps_names_and_types_valid_and_fixed(): void
    {
        $a=$this->accounts('Direct',2);
        self::assertSame('joined',(new JoinService(new RulesetStore()))->join($this->round,$a[0],'First','TYPE-02'));
        DB::table('round_registrations')->insert(['round_id'=>$this->round,'account_id'=>$a[1]]);
        $good=(array)DB::table('empires')->first();unset($good['id'],$good['name_key']);$good=['account_id'=>$a[1],'name'=>'Second']+$good;
        foreach ([['character_type'=>'TYPE-09'],['character_type'=>null]] as $bad) { $this->refused('not in the round rules',fn()=>DB::table('empires')->insert($bad+$good)); }
        $this->refused('name required',fn()=>DB::table('empires')->insert(['name'=>null]+$good));
        $this->refused('empires_name_idx',fn()=>DB::table('empires')->insert(['name'=>'F-I-R-S-T']+$good));
        foreach (['a b','<b>x</b>',' lead'] as $name) { $this->refused('check constraint',fn()=>DB::table('empires')->insert(['name'=>$name]+$good)); }
        foreach (['name'=>'Renamed','character_type'=>'TYPE-01'] as $field=>$value) {
            $this->refused('fixed for the round',fn()=>DB::table('empires')->update([$field=>$value]));
        }
        self::assertSame(['First'],DB::table('empires')->pluck('name')->all());
    }

    private function signIn(string $name): void
    {
        $this->send('/login',['name'=>$name,'password'=>self::PASSWORD])->assertRedirect('/headquarters');
    }

    private function refused(string $message,\Closure $write): void
    {
        try { DB::transaction($write); }
        catch (QueryException $e) { self::assertStringContainsString($message,$e->getMessage());return; }
        self::fail("Accepted: $message");
    }
}
