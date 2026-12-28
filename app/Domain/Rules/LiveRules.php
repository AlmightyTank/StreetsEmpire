<?php
declare(strict_types=1);
namespace App\Domain\Rules;

use App\Domain\Empire\CharacterTypes;

/** Shape and range checks for rules a real round may use. Values live in rules/live/*.json, never here. */
final class LiveRules
{
    public const EDITION = 'streetsempire';
    private const STOCK = ['RES-003','RES-004','RES-005','RES-006','RES-007','RES-008','RES-009','RES-010','RES-011','RES-012','RES-013'];
    /** The only city that exists until v0.4L. */
    private const CITY = 'CITY-001';
    private const MAX_STOCK = 1000000;

    public static function parse(string $json): \stdClass
    {
        $m = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        if (!$m instanceof \stdClass || !self::valid($m)) { throw new \InvalidArgumentException('Invalid live rules.'); }
        return $m;
    }

    public static function valid(\stdClass $m): bool
    {
        // Version 2 added character types. Rounds already running on version 1 rules stay valid.
        $v2 = ($m->schemaVersion ?? null) === 2;
        if (!self::keys($m, ['schemaVersion','revision','targetEdition','kind','status','ordinaryTurns','initial', ...($v2 ? ['characters'] : [])])
            || !in_array($m->schemaVersion, [1, 2], true) || ($v2 && !CharacterTypes::valid($m->characters)) || $m->targetEdition !== self::EDITION || $m->kind !== 'live'
            || !in_array($m->status, ['provisional','approved'], true)
            || !is_string($m->revision) || preg_match('/\ASE-LIVE-[0-9]{4}\z/D', $m->revision) !== 1) { return false; }
        $t = $m->ordinaryTurns; $i = $m->initial;
        if (!self::keys($t, ['grant','intervalSeconds','cap'])
            || !self::between($t->cap, 1, 10000) || !self::between($t->grant, 1, $t->cap) || !self::between($t->intervalSeconds, 60, 86400)) { return false; }
        if (!self::keys($i, ['cashCents','turns','city','payoutPercent','crewMorale','enforcerMorale','stock'])
            || !self::between($i->cashCents, 0, 1000000000) || !self::between($i->turns, 0, $t->cap)
            || $i->city !== self::CITY
            || !self::between($i->payoutPercent, 0, 100) || !self::between($i->crewMorale, 0, 100) || !self::between($i->enforcerMorale, 0, 100)
            || !self::keys($i->stock, self::STOCK)) { return false; }
        foreach ((array)$i->stock as $n) { if (!self::between($n, 0, self::MAX_STOCK)) { return false; } }
        return true;
    }

    /** Exactly these keys: a misspelt or extra setting is an error, not something to ignore. */
    private static function keys(mixed $o, array $expected): bool
    {
        if (!$o instanceof \stdClass) { return false; }
        $actual = array_keys(get_object_vars($o));
        sort($actual); sort($expected);
        return $actual === $expected;
    }

    private static function between(mixed $v, int $min, int $max): bool
    {
        return is_int($v) && $v >= $min && $v <= $max;
    }
}
