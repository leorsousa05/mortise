<?php
namespace Mortise\Live;

use Mortise\Runtime\Escape;

/** What a compiled live component prints with. resources/live/runtime.js does the same in the browser. */
final class Render
{
    public static function text(mixed $value): string
    {
        return Escape::text(Ops::print($value));
    }

    public static function attr(string $name, mixed $value): string
    {
        return Escape::attr($name, $value === null || is_bool($value) ? $value : Ops::print($value));
    }

    public static function url(string $name, mixed $value): string
    {
        return Escape::url($name, $value === null || is_bool($value) ? $value : Ops::print($value));
    }

    /** @param array<string, true> $seen */
    public static function key(array &$seen, mixed $key): string
    {
        $key = Ops::print($key);
        if (isset($seen[$key])) {
            throw new \LogicException("Two rows of {#each} have the key '$key'");
        }
        $seen[$key] = true;

        return $key;
    }

    /** One component never changes another's list or record. */
    public static function copy(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(self::copy(...), $value),
            $value instanceof \stdClass => (object) array_map(self::copy(...), (array) $value),
            default => $value,
        };
    }

    /** A live value as <Server> code expects it. */
    public static function php(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        return match (true) {
            is_array($value) => array_map(self::php(...), $value),
            is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX => (int) $value,
            default => $value,
        };
    }
}
