<?php
declare(strict_types=1);
namespace App\Application\Identity;

use App\Domain\Identity\AccountPolicy as Policy;
use App\Models\Account;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Internal session contract. No HTTP routes expose login, registration or account access.
 * Future private routes MUST use currentAccount(), never Auth::check() alone.
 */
final class AuthenticationService
{
    // Fixed dummy Argon2id digest of an undisclosed random value, not a usable account credential.
    private const DUMMY_HASH = '$argon2id$v=19$m=19456,t=2,p=1$aVVsVzc5d3M1R3hveWRBTg$OcJ03WaWXPHTs2EQdKIBzdRywF6srEnBZo8APKjHQ6o';

    public function login(string $login, string $password, string $trustedIp): bool
    {
        $guard = $this->guard();
        if ($guard->check() || !Policy::boundedPassword($password)) { return false; }
        $address = filter_var($trustedIp, FILTER_VALIDATE_IP);
        $secret = config('app.key');
        if ($address === false || !is_string($secret) || $secret === '') { return false; }
        $key = Policy::login($login);
        $accountBucket = hash_hmac('sha256','account:'.($key ?? '!invalid'),$secret);
        $ipBucket = hash_hmac('sha256','ip:'.bin2hex(inet_pton($address)),$secret);
        // Charged and committed first, so one address never holds its counter locked while hashing.
        if (!$this->chargeAddress($ipBucket)) { return false; }
        $started = false;
        try {
            return DB::transaction(function () use ($guard,$key,$password,$accountBucket,&$started): bool {
                // Attempts on one account take turns, so the failure limit is exact and at most one hash
                // runs per account. Other accounts are not delayed. PHP-FPM's worker count bounds the total.
                DB::statement("set local lock_timeout = '5s'");
                [$window,$failures] = $this->lockBucket($accountBucket);
                if ($failures === null || $failures >= Policy::ACCOUNT_FAILURE_LIMIT) { return false; }
                $account = $key === null ? null : Account::query()->where('login_key',$key)->lockForUpdate()->first();
                $valid = Policy::verify($password,$account?->password ?? self::DUMMY_HASH);
                if (!$valid || $account === null || $account->status !== 'active') {
                    $this->setBucket($accountBucket,$window,$failures+1);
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

    /** Counts one attempt against the address, including attempts on throttled accounts. */
    private function chargeAddress(string $key): bool
    {
        return DB::transaction(function () use ($key): bool {
            [$window,$attempts] = $this->lockBucket($key);
            if ($attempts === null || $attempts >= Policy::IP_ATTEMPT_LIMIT) { return false; }
            $this->setBucket($key,$window,$attempts+1);
            // Skipping locked rows means this cleanup can never wait, so it cannot deadlock.
            DB::delete('delete from account_login_buckets where bucket_key in (select bucket_key from account_login_buckets where window_start < ? order by window_start limit 100 for update skip locked)', [$window-Policy::LOGIN_WINDOW]);
            return true;
        },1);
    }

    /**
     * Creates or resets the counter for the current window and holds its row lock until commit.
     * @return array{int,?int} window and attempts; null attempts means the database clock went backwards.
     */
    private function lockBucket(string $key): array
    {
        $row = DB::selectOne('insert into account_login_buckets as b (bucket_key,window_start,attempts) values (?,?,0)
            on conflict (bucket_key) do update set
                attempts = case when b.window_start < excluded.window_start then 0 else b.attempts end,
                window_start = greatest(b.window_start,excluded.window_start)
            returning window_start, attempts', [$key,Policy::window($this->clock())]);
        $window = (int)$row->window_start;
        // Read the clock again: the window may have rolled over while waiting for the lock.
        return [$window,$window > Policy::window($this->clock()) ? null : (int)$row->attempts];
    }

    private function setBucket(string $key,int $window,int $attempts): void
    {
        DB::table('account_login_buckets')->updateOrInsert(['bucket_key'=>$key],['window_start'=>$window,'attempts'=>$attempts]);
    }
}
