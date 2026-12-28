<?php
declare(strict_types=1);
namespace App\Domain\Empire;

/** Character types. Names and numbers live in each round's rules; this holds what every set must satisfy. */
final class CharacterTypes
{
    /** In every one of these, more is better for the player. */
    public const EFFECTS = ['income' => 'Income', 'recruiting' => 'Recruiting', 'attack' => 'Attack', 'defence' => 'Defence', 'spying' => 'Spying'];
    private const MAX_PERCENT = 50;

    public static function valid(mixed $types): bool
    {
        if (!$types instanceof \stdClass) { return false; }
        $all = get_object_vars($types); $names = [];
        if (count($all) < 2 || count($all) > 12) { return false; }
        foreach ($all as $id => $t) {
            if (preg_match('/\ATYPE-[0-9]{2}\z/D', (string) $id) !== 1 || !$t instanceof \stdClass || !self::keys($t, ['name', 'summary', 'percent'])
                || !is_string($t->name) || preg_match('/\A[A-Z][a-z]{2,15}\z/D', $t->name) !== 1 || in_array($t->name, $names, true)
                || !is_string($t->summary) || preg_match("/\A[A-Za-z0-9 ,.'-]{1,100}\z/D", $t->summary) !== 1
                || !$t->percent instanceof \stdClass || !self::keys($t->percent, array_keys(self::EFFECTS))) { return false; }
            foreach (get_object_vars($t->percent) as $p) { if (!is_int($p) || abs($p) > self::MAX_PERCENT) { return false; } }
            $values = get_object_vars($t->percent);
            if (max($values) <= 0 || min($values) >= 0) { return false; }
            $names[] = $t->name;
        }
        // No type may match or beat another at everything.
        foreach ($all as $a => $x) { foreach ($all as $b => $y) { if ($a !== $b && self::covers($x->percent, $y->percent)) { return false; } } }
        return true;
    }

    /** floor(amount x (100 + percent) / 100), exact for every amount that fits. */
    public static function apply(int $amount, int $percent): int
    {
        if ($percent < -self::MAX_PERCENT || $percent > self::MAX_PERCENT) { throw new \DomainException('Invalid type effect.'); }
        $factor = 100 + $percent;
        return CheckedAmount::add(CheckedAmount::multiply(intdiv($amount, 100), $factor), intdiv(CheckedAmount::multiply($amount % 100, $factor), 100));
    }

    /** For pages. @return array<string,array{name:string,summary:string,good:array<string,int>,bad:array<string,int>}> */
    public static function describe(?\stdClass $types): array
    {
        $out = [];
        foreach ($types === null ? [] : get_object_vars($types) as $id => $t) {
            $effects = [];
            foreach (self::EFFECTS as $key => $label) { $effects[$label] = $t->percent->{$key}; }
            $out[$id] = ['name' => $t->name, 'summary' => $t->summary,
                'good' => array_filter($effects, fn (int $p) => $p > 0), 'bad' => array_filter($effects, fn (int $p) => $p < 0)];
        }
        ksort($out);
        return $out;
    }

    private static function covers(\stdClass $x, \stdClass $y): bool
    {
        foreach (self::EFFECTS as $key => $_) { if ($x->{$key} < $y->{$key}) { return false; } }
        return true;
    }

    private static function keys(\stdClass $o, array $expected): bool
    {
        $actual = array_keys(get_object_vars($o));
        sort($actual); sort($expected);
        return $actual === $expected;
    }
}
