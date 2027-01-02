<?php
namespace Mortise\Runtime {

use Mortise\Http\Request;

function request(): Request
{
    return Context::$request
        ?? throw new \LogicException('request() is not available on a static page; add dynamic; to <Server>');
}

function notFound(): never
{
    throw new NotFound();
}

/** Stays on this site, so that passing on a visitor's "next" cannot send them elsewhere. */
function redirect(string $url, bool $external = false): never
{
    $allowed = $external ? '~^(https?://|/(?![/\\\\]))~i' : '~^/(?![/\\\\])~';
    if (!preg_match($allowed, $url) || preg_match('/[\x00-\x1F\x7F]/', $url)) {
        throw new \InvalidArgumentException('redirect() needs a path starting with /, or external: true for another site');
    }

    throw new Redirect($url);
}

/** @param array<string, string> $errors */
function invalid(array $errors, int $status = 422): never
{
    throw new Invalid($errors, $status);
}
}

namespace Mortise {
    /** Adds what a visitor sent, with the date, to storage/<name>.jsonl. */
    function save(string $name, array $data): void
    {
        Runtime\Saved::add($name, $data);
    }

    /** A path from the top of the project; on a built site, from dist/private. */
    function root(string $path = ''): string
    {
        $root = Runtime\Context::$root ?? throw new \LogicException('root() needs a project; none is running');

        if (Runtime\Context::$storage !== null && preg_match('~^storage(?=$|[/\\\\])~', $path)) {
            return Runtime\Context::$storage . substr($path, 7);
        }

        return $path === '' ? $root : "$root/$path";
    }
}
