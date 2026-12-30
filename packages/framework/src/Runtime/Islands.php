<?php
namespace Mortise\Runtime;

/** The browser runtime that the build copies into public/_mortise/. */
final class Islands
{
    public static function runtimeSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/runtime.js');
    }

    /** Named after its content, so a browser can keep it forever. */
    public static function runtimeUrl(): string
    {
        static $url;

        return $url ??= '/_mortise/runtime-' . substr(hash('sha256', self::runtimeSource()), 0, 10) . '.js';
    }
}
