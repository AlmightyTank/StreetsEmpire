<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** The public name of an empire. Never the login name. */
final class EmpireName
{
    public const MIN = 3;
    public const MAX = 24;
    private const STAFF = ['admin','admins','administrator','mod','moderator','moderators','staff','support','official','system','operator','root'];

    /** The tidied name, or null if it is not allowed. */
    public static function clean(string $name): ?string
    {
        if (strlen($name) > 200) { return null; }
        $name = trim((string) preg_replace('/ +/', ' ', $name));
        if (preg_match("/\A[A-Za-z0-9](?:[A-Za-z0-9 '-]*[A-Za-z0-9])?\z/D", $name) !== 1 || strlen($name) > self::MAX || strlen(self::key($name)) < self::MIN) { return null; }
        $words = preg_split("/[ '-]+/", strtolower($name));
        if (array_intersect([...$words, self::key($name)], self::STAFF) !== [] || str_contains(self::key($name), 'streetsempire')) { return null; }
        return $name;
    }

    /** Names that differ only in capitals, spaces or punctuation count as the same. The database computes this too. */
    public static function key(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }
}
