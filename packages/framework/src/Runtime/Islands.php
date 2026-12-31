<?php
namespace Mortise\Runtime;

/** The browser runtime that the build copies into public/_mortise/. */
final class Islands
{
    public static function runtimeSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/runtime.js');
    }

    /** Where a script is served. Named after its content, so a browser can keep it forever. */
    public static function url(string $file, string $code): string
    {
        $name = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($file, PATHINFO_FILENAME))), '-');

        return "/_mortise/$name-" . substr(hash('sha256', $code), 0, 10) . '.js';
    }

    public static function runtimeUrl(): string
    {
        static $url;

        return $url ??= self::url('runtime.js', self::runtimeSource());
    }
}
