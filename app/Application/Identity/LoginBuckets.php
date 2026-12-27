<?php
declare(strict_types=1);
namespace App\Application\Identity;

use App\Domain\Identity\AccountPolicy as Policy;
use Illuminate\Support\Facades\DB;

/** Counters per 15-minute window. Names and addresses are stored only as keyed hashes. */
final class LoginBuckets
{
    /** Highest value the table accepts; counting simply stops there. */
    private const MAX = 1000;

    public static function key(string $subject): string
    {
        $secret = config('app.key');
        if (!is_string($secret) || $secret === '') { throw new \LogicException('Application key required.'); }
        return hash_hmac('sha256',$subject,$secret);
    }

    /** Current count without waiting for anyone. */
    public function count(string $key): int
    {
        return (int)(DB::table('account_login_buckets')->where('bucket_key',$key)->where('window_start','>=',$this->window())->value('attempts') ?? 0);
    }

    /** Current count, holding this counter until commit so the next holder sees the result. */
    public function lock(string $key): int { return $this->upsert($key,0); }

    public function add(string $key): int { return $this->upsert($key,1); }

    /** Removes expired counters. Skipping locked rows means it never waits, so it cannot deadlock. */
    public function prune(): void
    {
        DB::delete('delete from account_login_buckets where bucket_key in (select bucket_key from account_login_buckets where window_start < ? order by window_start limit 100 for update skip locked)', [$this->window()-Policy::LOGIN_WINDOW]);
    }

    private function upsert(string $key,int $add): int
    {
        return (int)DB::selectOne('insert into account_login_buckets as b (bucket_key,window_start,attempts) values (?,?,?)
            on conflict (bucket_key) do update set
                attempts = case when b.window_start < excluded.window_start then excluded.attempts else least(b.attempts + excluded.attempts, ?) end,
                window_start = greatest(b.window_start,excluded.window_start)
            returning attempts', [$key,$this->window(),$add,self::MAX])->attempts;
    }

    private function window(): int
    {
        return Policy::window((int)DB::selectOne('select floor(extract(epoch from clock_timestamp()))::bigint as n')->n);
    }
}
