<?php
declare(strict_types=1);
namespace Tests\Concurrency;

use App\Application\Rounds\LiveRoundService;
use App\Application\Rounds\RoundService;
use App\Application\Rules\RulesetStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedSchema;
use Tests\TestCase;

/** Pages as a browser sees them, with form tokens enforced, and live rounds beside test-only ones. */
final class LiveAccountsTest extends TestCase
{
    use IsolatedSchema;

    private const PASS='correct horse battery staple';
    private string $address='192.0.2.10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchema();
        $this->migrateSchema();
        // The framework skips form tokens in the "testing" environment, so run these as a normal site.
        $this->app->instance('env','local');
    }

    protected function tearDown(): void
    {
        try { $this->closeSchema(); }
        finally { parent::tearDown(); }
    }

    public function test_visitor_registers_logs_out_and_logs_in(): void
    {
        $this->page('get','/')->assertOk()->assertSee('Version v'.trim((string)file_get_contents(base_path('VERSION'))))
            ->assertSee('No round is scheduled.')->assertHeader('X-Content-Type-Options','nosniff');
        $this->page('get','/account')->assertRedirect('/login');
        $before=$this->cookie();
        $this->send('/register',['name'=>'NewPlayer','password'=>self::PASS,'password_again'=>self::PASS])->assertRedirect('/account');
        self::assertNotSame($before,$this->cookie(),'The session must change at login.');
        $this->page('get','/account')->assertOk()->assertSee('NewPlayer')->assertSee('Welcome!');
        $this->page('get','/register')->assertRedirect('/account');
        $this->page('get','/login')->assertRedirect('/account');
        $stolen=$this->cookie();
        $this->send('/logout',[],'/account')->assertRedirect('/');
        $this->page('get','/account')->assertRedirect('/login');
        $this->withCookie(config('session.cookie'),$stolen);
        $this->page('get','/account')->assertRedirect('/login');
        $this->send('/login',['name'=>'newplayer','password'=>'not the password'])->assertRedirect('/login');
        $this->page('get','/login')->assertSee('Wrong name or password.')->assertSee('value="newplayer"',false)->assertDontSee('not the password');
        $this->send('/login',['name'=>'newplayer','password'=>self::PASS])->assertRedirect('/account');
        $this->page('get','/account')->assertOk()->assertSee('NewPlayer');
        // An expired login must not get in the way of a new one.
        DB::table('account_sessions')->update(['issued_at'=>1,'last_seen_at'=>1]);
        $this->page('get','/login')->assertOk()->assertSee('Password');
        $this->send('/login',['name'=>'newplayer','password'=>self::PASS])->assertRedirect('/account');
    }

    public function test_registration_explains_refusals_and_can_be_closed(): void
    {
        $try=function (string $name,string $password,string $again): TestResponse {
            $this->send('/register',['name'=>$name,'password'=>$password,'password_again'=>$again])->assertRedirect('/register');
            return $this->page('get','/register')->assertOk();
        };
        $try('NewPlayer',self::PASS,'something else entirely')->assertSee('do not match')->assertSee('value="NewPlayer"',false);
        $try('NewPlayer','short','short')->assertSee('not allowed');
        $try('<script>alert(1)</script>',self::PASS,self::PASS)->assertSee('not allowed')->assertDontSee('<script>',false);
        $this->accounts('Taken',1);
        $try('TAKEN0',self::PASS,self::PASS)->assertSee('That name is taken');
        config(['game.registration_open'=>false]);
        $try('NewPlayer',self::PASS,self::PASS)->assertSee('Registration is closed.')->assertDontSee('<form method="post" action="/register">',false);
        self::assertSame(1,DB::table('accounts')->count());
        // Arrays in place of text are refused, not a crash.
        $this->send('/login',['name'=>['a'],'password'=>['b']])->assertRedirect('/login');
    }

    public function test_forged_and_tokenless_forms_change_nothing(): void
    {
        $this->accounts('Target',1);
        $this->page('get','/login');
        $form=['name'=>'Target0','password'=>self::PASSWORD];
        foreach (['/login','/register','/logout'] as $url) {
            $this->page('post',$url,$form)->assertStatus(419)->assertSee('This form expired');
            $this->page('post',$url,$form+['_token'=>str_repeat('x',40)])->assertStatus(419);
            $this->page('post',$url,$form,['HTTP_SEC_FETCH_SITE'=>'same-origin'])->assertStatus(419);
        }
        self::assertSame(0,DB::table('account_sessions')->count());
        self::assertSame(1,DB::table('accounts')->count());
        $this->send('/login',$form)->assertRedirect('/account');
        $this->page('post','/logout')->assertStatus(419);
        $this->page('get','/logout')->assertStatus(405);
        $this->page('get','/account')->assertOk();
    }

    public function test_wrong_passwords_from_one_address_do_not_lock_the_owner_out(): void
    {
        $this->accounts('Owner',1);
        $this->address='198.51.100.7';
        for ($i=0;$i<8;$i++) { $this->send('/login',['name'=>'Owner0','password'=>'a wrong passphrase'])->assertRedirect('/login'); }
        $this->send('/login',['name'=>'Owner0','password'=>self::PASSWORD])->assertRedirect('/login');
        $this->address='192.0.2.10';
        $this->send('/login',['name'=>'Owner0','password'=>self::PASSWORD])->assertRedirect('/account');
    }

    public function test_live_round_is_scheduled_shown_and_advanced_by_time(): void
    {
        $this->artisan('rounds:schedule',['rules'=>'../../composer.json'])->assertExitCode(1);
        $this->artisan('rounds:schedule',['rules'=>'SE-LIVE-0001.json','--starts'=>'yesterday'])->assertExitCode(1);
        $this->artisan('rounds:schedule',['rules'=>'SE-LIVE-0001.json','--starts'=>'2030-01-02 03:04','--ends'=>'2030-02-02'])->assertExitCode(0);
        $this->page('get','/')->assertOk()->assertSee('2 Jan 2030, 03:04')->assertSee('Joining a round is not built yet.');
        self::assertSame('REGISTRATION',DB::table('rounds')->value('state'));
        $this->artisan('rounds:schedule',['rules'=>'SE-LIVE-0001.json'])->expectsOutput('Another live round has not finished yet.')->assertExitCode(1);
        self::assertSame(1,DB::table('rounds')->count());
        $rules=DB::table('rulesets')->first();
        self::assertSame(['live','SE-LIVE-0001'],[$rules->kind,$rules->revision]);
        // The same revision can never return with different values.
        $changed=str_replace('"cashCents": 500000','"cashCents": 500001',file_get_contents(base_path('rules/live/SE-LIVE-0001.json')),$n);
        self::assertSame(1,$n);
        try { (new RulesetStore())->publishLive($changed);self::fail('Changed rules were published.'); }
        catch (\LogicException $e) { self::assertSame('Immutable revision conflict.',$e->getMessage()); }
    }

    public function test_live_round_runs_through_its_whole_life(): void
    {
        $rounds=new LiveRoundService(new RulesetStore());$now=$this->clock();
        $id=$rounds->schedule(file_get_contents(base_path('rules/live/SE-LIVE-0001.json')),$now-1,$now+2,$now+4,10);
        $state=fn()=>DB::table('rounds')->where('id',$id)->value('state');
        $wait=fn(int $until)=>DB::selectOne('select pg_sleep(greatest(0, ? - extract(epoch from clock_timestamp())))',[$until]);
        self::assertSame(1,$rounds->advanceDue());self::assertSame('REGISTRATION',$state());self::assertSame(0,$rounds->advanceDue());
        $wait($now+2);self::assertSame(1,$rounds->advanceDue());self::assertSame('ACTIVE',$state());
        $wait($now+4);self::assertSame(3,$rounds->advanceDue());self::assertSame('ARCHIVED',$state());
        self::assertNull($rounds->current());
    }

    public function test_provisional_rules_are_refused_in_production(): void
    {
        $this->app->instance('env','production');
        $this->expectExceptionMessage('must be approved first');
        (new RulesetStore())->publishLive(file_get_contents(base_path('rules/live/SE-LIVE-0001.json')));
    }

    /** Uses a second, ordinary database, because the disposable one is allowed to hold test-only rounds. */
    public function test_ordinary_database_accepts_live_rounds_and_refuses_test_only_ones(): void
    {
        $home=config('database.connections.pgsql.database');$other='se_live_'.bin2hex(random_bytes(6));
        DB::statement("CREATE DATABASE $other");
        $path=config('database.connections.pgsql.search_path');
        try {
            config(['database.connections.pgsql.database'=>$other,'database.connections.pgsql.search_path'=>'public']);DB::purge('pgsql');
            self::assertSame($other,DB::selectOne('select current_database() as name')->name);
            $this->migrateSchema();
            $now=$this->clock();
            $id=(new LiveRoundService(new RulesetStore()))->schedule(file_get_contents(base_path('rules/live/SE-LIVE-0001.json')),$now-1,$now+600,$now+3600,10);
            self::assertSame(1,(new LiveRoundService(new RulesetStore()))->advanceDue());
            self::assertFalse(DB::selectOne('select se_storage_denied(?) as denied',[$id])->denied);
            self::assertTrue(DB::selectOne('select se_storage_denied(?) as denied',[$id+1])->denied);
            // The services refuse first...
            $this->app->instance('env','testing');
            try { (new RoundService(new RulesetStore()))->scheduleSynthetic($now-1,$now+600,$now+600,$now+3600,10);self::fail('Test-only round scheduled.'); }
            catch (\LogicException $e) { self::assertStringContainsString('disposable test DB',$e->getMessage()); }
            // ...and so does the database, for anything that goes round them.
            $rule=DB::table('rulesets')->insertGetId(['revision'=>'SE-SYNTHETIC-X','edition'=>'synthetic-only','kind'=>'synthetic','manifest_hash'=>str_repeat('a',64),'canonical_manifest'=>'{}']);
            $row=(array)DB::table('rounds')->where('id',$id)->first();unset($row['id']);
            $fake=['ruleset_id'=>$rule,'manifest_hash'=>str_repeat('a',64),'state'=>'SCHEDULED','revision'=>0];
            foreach (['synthetic'=>'Test-only rules cannot run here','live'=>'violates foreign key constraint'] as $kind=>$message) {
                if ($kind==='live') { DB::statement('DROP INDEX rounds_one_live_idx'); }
                try { DB::table('rounds')->insert(['ruleset_kind'=>$kind]+$fake+$row);self::fail("Forged $kind round stored."); }
                catch (QueryException $e) { self::assertStringContainsString($message,$e->getMessage()); }
            }
        } finally {
            config(['database.connections.pgsql.database'=>$home,'database.connections.pgsql.search_path'=>$path]);DB::purge('pgsql');
            DB::statement("DROP DATABASE IF EXISTS $other WITH (FORCE)");
        }
    }

    /** Loads the form's page, then submits it with that page's token, as a browser would. */
    private function send(string $url,array $data,?string $from=null): TestResponse
    {
        $html=$this->page('get',$from??$url)->getContent();
        $token=preg_match('/name="_token" value="([^"]+)"/',$html,$m)===1?$m[1]:csrf_token();
        return $this->page('post',$url,$data+['_token'=>$token]);
    }

    private function page(string $method,string $url,array $data=[],array $server=[]): TestResponse
    {
        Auth::forgetGuards();
        view()->share('player',null);
        $response=$this->call($method,$url,$data,$this->prepareCookiesForRequest(),[],$server+['REMOTE_ADDR'=>$this->address]);
        $cookie=$response->getCookie(config('session.cookie'));
        if ($cookie!==null) { $this->withCookie($cookie->getName(),$cookie->getValue()); }
        return $response;
    }

    private function cookie(): string
    {
        return $this->defaultCookies[config('session.cookie')]??'';
    }
}
