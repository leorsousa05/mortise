<?php
namespace Mortise\Live;

/**
 * What the live language does, in PHP. resources/live/ops.js does the same, and
 * tests/fixtures/live-cases.json holds both to it. Lists are arrays, records are objects.
 */
final class Ops
{
    public const LOWER = 'abcdefghijklmnopqrstuvwxyzàáâãäåæçèéêëìíîïðñòóôõöøùúûüýþÿœšžąćęłńśźżčďěňřťůğşαβγδεζηθικλμνξοπρστυφχψωабвгдежзийклмнопрстуфхцчшщъыьэюяё';
    public const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏÐÑÒÓÔÕÖØÙÚÛÜÝÞŸŒŠŽĄĆĘŁŃŚŹŻČĎĚŇŘŤŮĞŞΑΒΓΔΕΖΗΘΙΚΛΜΝΞΟΠΡΣΤΥΦΧΨΩАБВГДЕЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯЁ';
    private const SPACE = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';
    private const SYMBOLS = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'BRL' => 'R$'];
    private const NBSP = "\u{00A0}";

    public static function print(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_int($value), is_float($value) => self::number((float) $value),
            default => throw new \TypeError('Cannot print a ' . get_debug_type($value)),
        };
    }

    /** As JavaScript writes a number, at 15 significant digits. */
    private static function number(float $value): string
    {
        if ($value == 0 || !is_finite($value)) {
            return $value == 0 ? '0' : '';
        }
        [$digits, $point] = self::digits(abs($value));
        $length = strlen($digits);
        $text = match (true) {
            $length <= $point && $point <= 21 => $digits . str_repeat('0', $point - $length),
            0 < $point && $point <= 21 => substr($digits, 0, $point) . '.' . substr($digits, $point),
            -6 < $point && $point <= 0 => '0.' . str_repeat('0', -$point) . $digits,
            default => $digits[0] . ($length > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($point > 0 ? '+' : '') . ($point - 1),
        };

        return ($value < 0 ? '-' : '') . $text;
    }

    /**
     * The shortest digits that give the number back, as JavaScript finds them, cut to 15 with halves
     * going up. sprintf() alone rounds a half to even, and JavaScript does not.
     * @return array{string, int} the digits and where the point goes
     */
    private static function digits(float $value): array
    {
        for ($precision = 0; $precision < 17; $precision++) {
            $written = sprintf("%.{$precision}e", $value);
            if ((float) $written === $value) {
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', strtolower($written));
        $digits = preg_replace('/\D/', '', $mantissa);
        $point = (int) $exponent + 1;
        if (strlen($digits) > 15) {
            $head = (string) ((int) substr($digits, 0, 15) + ($digits[15] >= '5' ? 1 : 0));
            $point += strlen($head) - 15;
            $digits = $head;
        }

        return [rtrim($digits, '0'), $point];
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    private static function finite(float $value): ?float
    {
        return is_finite($value) ? $value : null;
    }

    public static function add(mixed $a, mixed $b): float|string|null
    {
        if (self::isNumber($a) && self::isNumber($b)) {
            return self::finite((float) $a + $b);
        }
        $text = static fn (mixed $v) => is_string($v) || self::isNumber($v);

        return $text($a) && $text($b) ? self::print($a) . self::print($b) : null;
    }

    public static function sub(mixed $a, mixed $b): ?float
    {
        return self::isNumber($a) && self::isNumber($b) ? self::finite((float) $a - $b) : null;
    }

    public static function mul(mixed $a, mixed $b): ?float
    {
        return self::isNumber($a) && self::isNumber($b) ? self::finite((float) $a * $b) : null;
    }

    public static function div(mixed $a, mixed $b): ?float
    {
        return self::isNumber($a) && self::isNumber($b) && $b != 0 ? self::finite((float) $a / $b) : null;
    }

    public static function mod(mixed $a, mixed $b): ?float
    {
        return self::isNumber($a) && self::isNumber($b) && $b != 0 ? self::finite(fmod((float) $a, (float) $b)) : null;
    }

    public static function neg(mixed $a): ?float
    {
        return self::isNumber($a) ? -(float) $a : null;
    }

    public static function not(mixed $a): bool
    {
        return $a !== true;
    }

    /** By content: two lists or records with the same values are equal. */
    public static function eq(mixed $a, mixed $b): bool
    {
        if (self::isNumber($a) && self::isNumber($b)) {
            return (float) $a === (float) $b;
        }
        if (is_object($a) && is_object($b)) {
            $a = get_object_vars($a);
            $b = get_object_vars($b);
        } elseif (!is_array($a) || !is_array($b)) {
            return $a === $b;
        }
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (!array_key_exists($key, $b) || !self::eq($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }

    public static function lt(mixed $a, mixed $b): bool
    {
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a < $b;
        }

        return is_string($a) && is_string($b) && strcmp($a, $b) < 0;
    }

    public static function lte(mixed $a, mixed $b): bool
    {
        $comparable = (self::isNumber($a) && self::isNumber($b)) || (is_string($a) && is_string($b));

        return $comparable && !self::lt($b, $a);
    }

    /** @return list<string> */
    private static function characters(string $text): array
    {
        return preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function get(mixed $of, mixed $key): mixed
    {
        if (is_object($of)) {
            $key = self::print($key);

            return !str_starts_with($key, "\0") && property_exists($of, $key) ? $of->$key : null;
        }
        if (!is_array($of) && !is_string($of)) {
            return null;
        }
        if ($key === 'length') {
            return (float) self::length($of);
        }
        if (!self::isNumber($key) || $key < 0 || floor($key) != $key) {
            return null;
        }

        $items = is_array($of) ? $of : self::characters($of);

        // Compared before the cast: a huge number would wrap around to a small one.
        return $key < count($items) ? $items[(int) $key] : null;
    }

    public static function set(mixed $record, string $key, mixed $value): void
    {
        if (is_object($record)) {
            $record->$key = $value;
        }
    }

    public static function length(mixed $of): float
    {
        return (float) (is_array($of) ? count($of) : (is_string($of) ? count(self::characters($of)) : 0));
    }

    public static function items(mixed $list): array
    {
        return is_array($list) ? array_values($list) : [];
    }

    public static function filter(mixed $list, \Closure $keep): array
    {
        return array_values(array_filter(self::items($list), fn ($item) => $keep($item) === true));
    }

    public static function map(mixed $list, \Closure $to): array
    {
        return array_map($to, self::items($list));
    }

    public static function find(mixed $list, \Closure $match): mixed
    {
        return self::filter($list, $match)[0] ?? null;
    }

    public static function some(mixed $list, \Closure $match): bool
    {
        return self::filter($list, $match) !== [];
    }

    public static function every(mixed $list, \Closure $match): bool
    {
        return count(self::filter($list, $match)) === count(self::items($list));
    }

    public static function sum(mixed $list, ?\Closure $of = null): float
    {
        $values = $of ? self::map($list, $of) : self::items($list);

        return (float) array_sum(array_filter($values, self::isNumber(...)));
    }

    /** Numbers first, then text by character code; anything else stays where it is. */
    public static function sort(mixed $list, ?\Closure $by = null): array
    {
        $items = self::items($list);
        $rank = static fn (mixed $v) => self::isNumber($v) ? 0 : (is_string($v) ? 1 : 2);
        usort($items, static function ($a, $b) use ($by, $rank) {
            [$a, $b] = $by ? [$by($a), $by($b)] : [$a, $b];

            return match (true) {
                $rank($a) !== $rank($b) => $rank($a) <=> $rank($b),
                $rank($a) === 0 => $a <=> $b,
                $rank($a) === 1 => strcmp($a, $b) <=> 0,
                default => 0,
            };
        });

        return $items;
    }

    /** As JavaScript's slice: a negative number counts from the end. */
    public static function slice(mixed $of, mixed $start, mixed $end = null): array|string
    {
        $items = is_string($of) ? self::characters($of) : self::items($of);
        $count = count($items);
        $at = static function (mixed $v, int $else) use ($count): int {
            $v = self::isNumber($v) ? ($v < 0 ? ceil($v) : floor($v)) : $else;

            // Bounded before the cast, which wraps huge numbers around.
            return (int) ($v < 0 ? max($count + $v, 0) : min($v, $count));
        };
        $from = $at($start, 0);
        $part = array_slice($items, $from, max($at($end, $count) - $from, 0));

        return is_string($of) ? implode('', $part) : $part;
    }

    public static function includes(mixed $of, mixed $what): bool
    {
        if (is_string($of)) {
            return is_string($what) && str_contains($of, $what);
        }
        foreach (self::items($of) as $item) {
            if (self::eq($item, $what)) {
                return true;
            }
        }

        return false;
    }

    public static function join(mixed $list, mixed $with): string
    {
        return implode(self::print($with), array_map(self::print(...), self::items($list)));
    }

    private static function cased(mixed $text, string $from, string $to): ?string
    {
        return is_string($text) ? strtr($text, array_combine(self::characters($from), self::characters($to))) : null;
    }

    public static function toLowerCase(mixed $text): ?string
    {
        return self::cased($text, self::UPPER, self::LOWER);
    }

    public static function toUpperCase(mixed $text): ?string
    {
        return self::cased($text, self::LOWER, self::UPPER);
    }

    public static function trim(mixed $text): ?string
    {
        return is_string($text) ? preg_replace('/^' . self::SPACE . '+|' . self::SPACE . '+$/u', '', $text) : null;
    }

    /** Halves go away from zero. */
    public static function round(mixed $value): ?float
    {
        if (!self::isNumber($value)) {
            return null;
        }
        $size = abs((float) $value);
        $whole = floor($size);
        $whole += $size - $whole >= 0.5 ? 1 : 0;

        return $value < 0 ? -$whole : $whole;
    }

    /** Down to a whole number. */
    public static function floor(mixed $value): ?float
    {
        return self::isNumber($value) ? \floor((float) $value) : null;
    }

    private static function extreme(array $values, callable $pick): ?float
    {
        $values = is_array($values[0] ?? null) ? $values[0] : $values;

        return $values !== [] && array_filter($values, self::isNumber(...)) === $values ? (float) $pick($values) : null;
    }

    public static function min(mixed ...$values): ?float
    {
        return self::extreme($values, \min(...));
    }

    public static function max(mixed ...$values): ?float
    {
        return self::extreme($values, \max(...));
    }

    /** @return array{string, string, bool} thousands, decimal point, and whether the symbol comes first */
    private static function locale(string $language): array
    {
        $language = strtolower($language);

        return match (true) {
            $language === 'pt-br' => ['.', ',', true],
            in_array(explode('-', $language)[0], ['pt', 'de', 'es', 'fr', 'it'], true) => ['.', ',', false],
            default => [',', '.', true],
        };
    }

    /** @return array{string, string} the sign, and the digits without it */
    private static function fixed(float $value, int $decimals, string $language): array
    {
        [$thousands, $point] = self::locale($language);
        $scaled = abs($value) * 10 ** $decimals;
        $whole = floor($scaled);
        $whole += $scaled - $whole >= 0.5 ? 1 : 0;
        $digits = str_pad(self::number($whole), $decimals + 1, '0', STR_PAD_LEFT);
        $integer = substr($digits, 0, strlen($digits) - $decimals);
        $integer = preg_replace('/\B(?=(\d{3})+$)/', $thousands, $integer);

        return [$value < 0 && $whole > 0 ? '-' : '', $integer . ($decimals ? $point . substr($digits, -$decimals) : '')];
    }

    public static function formatNumber(mixed $value, mixed $decimals, string $language): ?string
    {
        if (!self::isNumber($value)) {
            return null;
        }
        // Too large to group in thousands.
        if (abs($value) >= 1e21) {
            return self::print($value);
        }
        $decimals = self::isNumber($decimals) ? \max(0, \min(10, (int) $decimals)) : 0;

        return implode('', self::fixed((float) $value, $decimals, $language));
    }

    public static function formatMoney(mixed $value, mixed $currency, string $language): ?string
    {
        if (!self::isNumber($value) || !is_string($currency)) {
            return null;
        }
        if (abs($value) >= 1e21) {
            return self::print($value) . self::NBSP . strtoupper($currency);
        }
        [$sign, $number] = self::fixed((float) $value, 2, $language);
        $code = strtoupper($currency);
        $symbol = self::SYMBOLS[$code] ?? $code;
        if (!self::locale($language)[2]) {
            return $sign . $number . self::NBSP . $symbol;
        }
        $space = isset(self::SYMBOLS[$code]) && strtolower($language) !== 'pt-br' ? '' : self::NBSP;

        return $sign . $symbol . $space . $number;
    }

    public static function addItem(mixed $list, mixed $item): array
    {
        return [...self::items($list), $item];
    }

    public static function removeItem(mixed $list, mixed $item): array
    {
        return array_values(array_filter(self::items($list), fn ($one) => !self::eq($one, $item)));
    }

    /** The items equal to $item, with the fields of $changes. */
    public static function updateItem(mixed $list, mixed $item, mixed $changes): array
    {
        return array_map(fn ($one) => self::eq($one, $item) && is_object($one) && is_object($changes)
            ? (object) (get_object_vars($changes) + get_object_vars($one))
            : $one, self::items($list));
    }
}
