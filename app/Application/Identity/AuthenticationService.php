<?php
declare(strict_types=1);
namespace App\Application\Identity;

use App\Domain\Identity\AccountPolicy as Policy;
use App\Models\Account;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Session contract. Private routes MUST use currentAccount() (the RequirePlayer middleware), never Auth::check() alone.
 */
final class AuthenticationService
{
    // Fixed dummy Argon2id digest of an undisclosed random value, not a usable account credential.
    private const DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$aVVsVzc5d3M1R3hveWRBTg$OcJ03WaWXPHTs2EQdKIBzdRywF6srEnBZo8APKjHQ6o';

    public function __construct(private readonly LoginBuckets $buckets = new LoginBuckets()) {}

    public function login(string $login, string $password, string $trustedIp): bool
    {
        $guard = $this->guard();
        if ($guard->check() || !Policy::boundedPassword($password)) { return false; }
        $network = Policy::network($trustedIp);
        if ($network === null) { return false; }
        $key = Policy::login($login);
        $name = $key ?? '!invalid';
        $pair = LoginBuckets::key("pair:$name:$network");
        $byAddress = LoginBuckets::key("address:$network");
        $byAccount = LoginBuckets::key("account:$name");
        $started = false;
        try {
            return DB::transaction(function () use ($guard,$key,$password,$pair,$byAddress,$byAccount,&$started): bool {
                // Attempts on one account from one network take turns, so that limit is exact. Nobody else waits.
                // PHP-FPM's worker count bounds how many hashes run at once.
                DB::statement("set local lock_timeout = '5s'");
                if ($this->buckets->lock($pair) >= Policy::PAIR_FAILURE_LIMIT
                    || $this->buckets->count($byAddress) >= Policy::ADDRESS_FAILURE_LIMIT
                    || $this->buckets->count($byAccount) >= Policy::ACCOUNT_FAILURE_LIMIT) { return false; }
                // Hash before locking the account, so strangers' guesses never make its owner wait.
                $seen = $key === null ? null : Account::query()->where('login_key',$key)->first();
                $valid = Policy::verify($password,$seen?->password ?? self::DUMMY_HASH);
                $account = $valid && $seen !== null ? Account::query()->lockForUpdate()->find($seen->id) : null;
                if ($account === null || $account->status !== 'active' || !hash_equals($seen->password,$account->password)) {
                    // Always in this order, so two failures can never deadlock.
                    foreach ([$pair,$byAccount,$byAddress] as $bucket) { $this->buckets->add($bucket); }
                    $this->buckets->prune();
                    return false;
                }
                // Upgrade legacy lower-cost Argon2id hashes only; never downgrade stronger settings.
                $opts = password_get_info($account->password)['options'];
                $desired = Policy::PASSWORD_OPTIONS;
                foreach ($desired as $k=>$v) { $desired[$k] = max($v,(int)($opts[$k] ?? 0)); }
                if (password_needs_rehash($account->password,PASSWORD_ARGON2ID,$desired)) {
                    $account->password = password_hash($password,PASSWORD_ARGON2ID,$desired);
                    $account->save();
                }
                $started = true;
                $guard->login($account,false); // Laravel rotates session ID and destroys previous storage.
                $guard->getSession()->regenerateToken();
                $now = $this->clock();
                DB::table('account_sessions')->insert([
                    'session_hash'=>$this->sessionHash($guard),'account_id'=>$account->id,
                    'credential_version'=>$account->credential_version,'issued_at'=>$now,'last_seen_at'=>$now,
                ]);
                // Successful login evidence, never the session inactivity timestamp.
                // Only the disposable test stack records synthetic reward eligibility.
                if (app()->environment('testing') && config('database.connections.pgsql.host')==='test-db'
                    && DB::selectOne('select current_database() as name')->name==='streetsempire_test') {
                    $prior=DB::table('synthetic_login_events')->where('account_id',$account->id)->orderByDesc('id')->first();
                    if ($prior && (int)$prior->login_epoch>$now) { throw new \LogicException('Login clock regressed.'); }
                    DB::table('synthetic_login_events')->insert([
                        'account_id'=>$account->id,'session_hash'=>$this->sessionHash($guard),
                        'login_epoch'=>$now,'previous_login_epoch'=>$prior ? (int)$prior->login_epoch : null,
                    ]);
                }
                return true;
            },1);
        } catch (\Throwable $e) {
            if ($started) { $this->clear($guard); }
            throw $e; // Caller must return a generic unavailable response, not exception details.
        }
    }

    public function currentAccount(): ?Account
    {
        $guard = $this->guard();
        $id = $guard->id();
        if ($id === null) { return null; }
        try {
            $account = DB::transaction(function () use ($guard,$id): ?Account {
                // Consistent lock order: account, then grant; same as revocation.
                $account = Account::query()->lockForUpdate()->find($id);
                $hash = $this->sessionHash($guard);
                $grant = DB::table('account_sessions')->where('session_hash',$hash)->lockForUpdate()->first();
                $now = $this->clock();
                if ($account === null || $account->status !== 'active' || $grant === null
                    || (int)$grant->account_id !== (int)$id
                    || (int)$grant->credential_version !== $account->credential_version
                    || !Policy::sessionValid((int)$grant->issued_at,(int)$grant->last_seen_at,$now)) {
                    if ($grant !== null && (int)$grant->account_id === (int)$id) {
                        DB::table('account_sessions')->where('session_hash',$hash)->delete();
                    }
                    return null;
                }
                DB::table('account_sessions')->where('session_hash',$hash)->update(['last_seen_at'=>$now]);
                return $account;
            },1);
        } catch (\Throwable $e) {
            $this->clear($guard);
            throw $e;
        }
        if ($account === null) { $this->clear($guard); }
        return $account;
    }

    public function logout(): void
    {
        $guard = $this->guard();
        try {
            DB::table('account_sessions')->where('session_hash',$this->sessionHash($guard))->delete();
        } finally {
            $this->clear($guard);
        }
    }

    private function guard(): SessionGuard
    {
        $guard = Auth::guard('web');
        if (!$guard instanceof SessionGuard) { throw new \LogicException('Session guard required.'); }
        return $guard;
    }

    private function clear(SessionGuard $guard): void
    {
        try { $guard->logout(); }
        finally {
            $guard->getSession()->invalidate();
            $guard->getSession()->regenerateToken();
        }
    }

    private function sessionHash(SessionGuard $guard): string
    {
        return hash('sha256',$guard->getSession()->getId());
    }

    private function clock(): int
    {
        return (int) DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as now_epoch')->now_epoch;
    }
}
