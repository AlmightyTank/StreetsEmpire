<?php
declare(strict_types=1);
namespace App\Domain\Identity;

/** Dependency-free input and session policy. No game rules or public admission. */
final class AccountPolicy
{
    public const IDLE_SECONDS = 7200;
    public const ABSOLUTE_SECONDS = 86400;
    public const PASSWORD_OPTIONS = ['memory_cost'=>19456, 'time_cost'=>2, 'threads'=>1];
    public const LOGIN_WINDOW = 900;
    /** Wrong passwords for one account from one address. Only that pairing is then refused. */
    public const PAIR_FAILURE_LIMIT = 5;
    /** Wrong passwords from one address across every account. */
    public const ADDRESS_FAILURE_LIMIT = 30;
    /** Wrong passwords for one account across every address: high, because reaching it shuts the owner out too. */
    public const ACCOUNT_FAILURE_LIMIT = 100;
    public const ADDRESS_REGISTRATION_LIMIT = 10;

    public static function login(string $value): ?string
    {
        if (strlen($value) > 32 || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_]{2,31}\z/D', $value)) {
            return null;
        }
        $key = strtolower($value);
        if (preg_match('/\A(?:admin|administrator|moderator|staff|operator|support|system|streetsempire|root|official)/D', $key)) {
            return null;
        }
        return $key;
    }

    public static function validPassword(string $value): bool
    {
        if (!self::boundedPassword($value) || preg_match_all('/./us', $value) < 15) {
            return false;
        }
        // Small local starter list; a maintained compromised-password corpus is a release dependency.
        return !in_array(strtolower($value), ['passwordpassword', 'password123456789', '123456789012345', 'qwertyuiopasdfgh', 'letmeinletmeinletmein'], true);
    }

    public static function boundedPassword(string $value): bool
    {
        return strlen($value) <= 1024 && !str_contains($value, "\0") && preg_match('//u', $value) === 1;
    }

    public static function hash(string $value): string
    {
        if (!self::validPassword($value)) {
            throw new \InvalidArgumentException('Invalid credentials.');
        }
        return password_hash($value, PASSWORD_ARGON2ID, self::PASSWORD_OPTIONS);
    }

    public static function verify(string $value, string $hash): bool
    {
        return self::boundedPassword($value) && password_get_info($hash)['algoName'] === 'argon2id' && password_verify($value, $hash);
    }

    public static function sessionValid(int $issued, int $last, int $now): bool
    {
        return $issued >= 0 && $issued <= $last && $last <= $now
            && $now - $last < self::IDLE_SECONDS && $now - $issued < self::ABSOLUTE_SECONDS;
    }

    /**
     * The network an address is counted under. A home IPv6 connection holds a whole /64 of addresses,
     * so counting single ones would make every limit meaningless.
     */
    public static function network(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) { return null; }
        $bytes = inet_pton($address);
        if (strlen($bytes) === 16) {
            $bytes = str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff") ? substr($bytes, 12) : substr($bytes, 0, 8);
        }
        return bin2hex($bytes);
    }

    public static function window(int $now): int
    {
        if ($now < 0) { throw new \InvalidArgumentException('Invalid clock.'); }
        return intdiv($now, self::LOGIN_WINDOW) * self::LOGIN_WINDOW;
    }
}
