<?php
declare(strict_types=1);
namespace App\Application\Identity;

use App\Domain\Identity\AccountPolicy as Policy;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

/** Trusted internal development API. Never bind these methods to public routes. */
final class AccountService
{
    public function register(string $login, string $password): ?Account
    {
        // No configuration switch or caller-supplied flag can open public admission.
        return null;
    }

    public function provisionLocal(string $login, string $password): ?Account
    {
        $this->requireLocalCli();
        $key = Policy::login($login);
        if ($key === null || !Policy::validPassword($password)) {
            return null;
        }
        $hash = Policy::hash($password);
        return DB::transaction(function () use ($login, $key, $hash): ?Account {
            $now = now();
            $inserted = DB::table('accounts')->insertOrIgnore([
                'login_key'=>$key, 'display_name'=>$login, 'password'=>$hash,
                'status'=>'active', 'credential_version'=>1,
                'created_at'=>$now, 'updated_at'=>$now,
            ]);
            return $inserted === 1 ? Account::query()->where('login_key',$key)->firstOrFail() : null;
        });
    }

    public function revokeLocal(int $id, bool $suspend = false): bool
    {
        $this->requireLocalCli();
        return DB::transaction(function () use ($id, $suspend): bool {
            $account = Account::query()->lockForUpdate()->find($id);
            if ($account === null) { return false; }
            if ($account->credential_version === PHP_INT_MAX) {
                throw new \OverflowException('Credential version exhausted.');
            }
            $account->credential_version++;
            if ($suspend) { $account->status = 'suspended'; }
            $account->save();
            DB::table('account_sessions')->where('account_id',$id)->delete();
            DB::table('sessions')->where('user_id',$id)->delete();
            return true;
        });
    }

    private function requireLocalCli(): void
    {
        if (PHP_SAPI !== 'cli' || !in_array(app()->environment(), ['local','testing'], true)) {
            throw new \LogicException('Local development only.');
        }
    }
}
