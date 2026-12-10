<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Identity\AccountService;
use App\Application\Identity\AuthenticationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IdentityFoundationTest extends TestCase
{
    private bool $fixtureTransaction = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('pgsql',config('database.default'));
        self::assertSame('test-db',config('database.connections.pgsql.host'));
        self::assertSame('streetsempire_test',DB::selectOne('select current_database() as name')->name);
        self::assertSame(180007,(int) DB::selectOne("select current_setting('server_version_num') as version")->version);
        $this->artisan('migrate',['--force'=>true])->assertExitCode(0);
        DB::beginTransaction();
        $this->fixtureTransaction = true;
    }

    protected function tearDown(): void
    {
        if ($this->fixtureTransaction) { DB::rollBack(); }
        parent::tearDown();
    }

    public function test_closed_registration_and_normalized_unique_accounts(): void
    {
        $s = new AccountService();
        self::assertNull($s->register('NewPlayer','a long local passphrase'));
        self::assertNull($s->provisionLocal('AdminPlayer','a long local passphrase'));
        $a = $s->provisionLocal('TestPlayer','  a long local passphrase  ');
        self::assertNotNull($a);
        self::assertSame('testplayer',$a->login_key);
        self::assertSame('TestPlayer',$a->display_name);
        self::assertNull($s->provisionLocal('TESTPLAYER','a different passphrase'));
        self::assertArrayNotHasKey('password',$a->toArray());
        self::assertSame('argon2id',password_get_info($a->password)['algoName']);
    }

    public function test_session_rotation_logout_and_replay_denial(): void
    {
        $a = (new AccountService())->provisionLocal('SessionPlayer','a long local passphrase');
        $s = new AuthenticationService();
        $guard = Auth::guard('web');
        $session = $guard->getSession();
        $old = $session->getId();
        self::assertTrue($s->login('SESSIONPLAYER','a long local passphrase','127.0.0.1'));
        $loggedIn = $session->getId();
        self::assertNotSame($old,$loggedIn);
        self::assertSame($a->id,$s->currentAccount()?->id);
        self::assertTrue(DB::table('account_sessions')->where('session_hash',hash('sha256',$loggedIn))->exists());
        $s->logout();
        self::assertNotSame($loggedIn,$session->getId());
        self::assertFalse(DB::table('account_sessions')->where('session_hash',hash('sha256',$loggedIn))->exists());
        // Simulate stale native guard data: authoritative grant must still reject.
        $session->setId($loggedIn);
        $guard->setUser($a);
        self::assertNull($s->currentAccount());
    }

    public function test_failure_budget_is_normalized_and_denies_correct_password_after_limit(): void
    {
        (new AccountService())->provisionLocal('LimitPlayer','a long local passphrase');
        $s = new AuthenticationService();
        for ($i=0;$i<5;$i++) {
            self::assertFalse($s->login($i%2?'LIMITPLAYER':'LimitPlayer','wrong password','127.0.0.2'));
        }
        self::assertFalse($s->login('limitplayer','a long local passphrase','127.0.0.3'));
    }

    public function test_throttled_account_still_consumes_ip_attempt_budget(): void
    {
        $accounts = new AccountService();
        $accounts->provisionLocal('BlockedPlayer','a long local passphrase');
        $accounts->provisionLocal('OtherPlayer','a long local passphrase');
        $s = new AuthenticationService();
        for ($i=0;$i<30;$i++) {
            self::assertFalse($s->login('BlockedPlayer','wrong password','127.0.0.5'));
        }
        self::assertFalse($s->login('OtherPlayer','a long local passphrase','127.0.0.5'));
        self::assertTrue($s->login('OtherPlayer','a long local passphrase','127.0.0.6'));
    }

    public function test_idle_expiry_and_suspension_revoke_authoritative_grants(): void
    {
        $accounts = new AccountService();
        $a = $accounts->provisionLocal('ExpiryPlayer','a long local passphrase');
        $s = new AuthenticationService();
        self::assertTrue($s->login('ExpiryPlayer','a long local passphrase','127.0.0.4'));
        $epoch = (int) DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n;
        DB::table('account_sessions')->where('account_id',$a->id)->update(['issued_at'=>$epoch-7200,'last_seen_at'=>$epoch-7200]);
        self::assertNull($s->currentAccount());
        // New guard instance resets Laravel's per-request logout state.
        Auth::forgetGuards();
        self::assertTrue($s->login('ExpiryPlayer','a long local passphrase','127.0.0.4'));
        self::assertTrue($accounts->revokeLocal($a->id,true));
        self::assertNull($s->currentAccount());
        Auth::forgetGuards();
        self::assertFalse($s->login('ExpiryPlayer','a long local passphrase','127.0.0.4'));
    }
}
