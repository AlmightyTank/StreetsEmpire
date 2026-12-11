<?php
declare(strict_types=1);
namespace App\Domain\Rules;

/** SE-CANON-01: integer-only JSON, bytewise sorted object keys, ordered arrays. */
final class CanonicalJson
{
    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value, 0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function decode(string $bytes): mixed
    {
        $value = json_decode($bytes, false, 64, JSON_THROW_ON_ERROR);
        if (self::encode($value) !== $bytes) {
            throw new \InvalidArgumentException('Noncanonical manifest bytes.');
        }
        return $value;
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function normalize(mixed $value, int $depth): mixed
    {
        if ($depth > 60) { throw new \InvalidArgumentException('Manifest nesting limit.'); }
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);
            $out = new \stdClass();
            foreach ($fields as $key => $item) { $out->{(string)$key} = self::normalize($item, $depth+1); }
            return $out;
        }
        if (is_array($value) && array_is_list($value)) {
            return array_map(fn($item) => self::normalize($item, $depth+1), $value);
        }
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) { return $value; }
        throw new \InvalidArgumentException('Unsupported manifest value; objects must be stdClass and numbers integers.');
    }
}
