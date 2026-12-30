<?php
namespace Mortise\Runtime;

/** Everything a compiled template prints goes through here. */
final class Escape
{
    private const SCHEMES = ['http', 'https', 'mailto', 'tel'];

    public static function str(mixed $value): string
    {
        if ($value === null || is_string($value) || is_int($value) || is_float($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \TypeError('Cannot print a value of type ' . get_debug_type($value));
    }

    public static function text(mixed $value): string
    {
        return htmlspecialchars(self::str($value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** ` name="value"`, or nothing when the value is false or null. */
    public static function attr(string $name, mixed $value): string
    {
        // ARIA states are words: aria-expanded="false" means something, a missing attribute does not.
        if (is_bool($value) && str_starts_with(strtolower($name), 'aria-')) {
            $value = $value ? 'true' : 'false';
        }
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return " $name";
        }

        return " $name=\"" . self::text($value) . '"';
    }

    /** A decoded path, written as a URL takes it. */
    public static function path(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    public static function url(string $name, mixed $value): string
    {
        if (!is_bool($value) && $value !== null) {
            // Converted once, so what is checked is what is printed.
            $value = self::str($value);
            $value = self::safeUrl($value) ? $value : '#';
        }

        return self::attr($name, $value);
    }

    public static function safeUrl(string $url): bool
    {
        // Browsers ignore whitespace and control characters inside a scheme.
        $bare = preg_replace('/[\x00-\x20\x7F]+/', '', $url);

        return !preg_match('/^([a-z][a-z0-9+.\-]*):/i', $bare, $m)
            || in_array(strtolower($m[1]), self::SCHEMES, true);
    }
}
