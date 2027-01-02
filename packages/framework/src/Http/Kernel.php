<?php
namespace Mortise\Http;

use Mortise\Runtime\Context;
use Mortise\Runtime\Escape;
use Mortise\Runtime\Invalid;
use Mortise\Runtime\NotFound;
use Mortise\Runtime\Redirect;
use Mortise\Runtime\Renderer;
use Mortise\Runtime\Spam;

/** Turns a request into a response, over classes that are already compiled and loaded. */
final class Kernel
{
    private const NEVER_CACHE = ['Cache-Control' => 'private, no-store'];

    private readonly \Closure $log;

    /**
     * @param array<string, class-string> $layouts by name
     * @param array<class-string, list<string>> $paths URLs that exist, per static page with a [parameter]
     */
    public function __construct(
        private readonly Router $router,
        private readonly array $layouts,
        private readonly string $siteUrl,
        private readonly ?string $notFoundPage = null,
        private readonly array $paths = [],
        private readonly bool $debug = false,
        ?\Closure $log = null,
        private readonly array $images = [],
        private readonly array $site = [],
        private readonly array $modules = [],
    ) {
        // Not the whole trace: its arguments can hold what a visitor typed, passwords included.
        $this->log = $log ?? static fn (\Throwable $e) => error_log($e::class . ": {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
    }

    public function handle(Request $request): Response
    {
        // A warning printed by PHP would show file paths and undo the status and headers.
        set_error_handler(function (int $level, string $message, string $file, int $line): bool {
            // A library behind a newer PHP still works: noted for the developer, and kept from $log,
            // which fails "build".
            if ($this->debug && (error_reporting() & $level & (E_DEPRECATED | E_USER_DEPRECATED))) {
                error_log("Deprecated: $message in $file:$line");
            } elseif (error_reporting() & $level) {
                $warning = new \ErrorException($message, 0, $level, $file, $line);
                $this->debug ? throw $warning : ($this->log)($warning);
            }

            return true;
        });
        // The host's setting must not decide what debug mode catches; "@" still silences.
        $reporting = error_reporting(E_ALL);
        // Anything echoed by load() or submit() is dropped.
        $buffers = ob_get_level();
        ob_start();
        try {
            $response = $this->respond($request);
        } catch (\Throwable $e) {
            ($this->log)($e);
            $detail = $this->debug ? '<pre>' . Escape::text((string) $e) . '</pre>' : '';
            $response = $this->plain(500, 'Server error', self::NEVER_CACHE, $detail);
        } finally {
            Context::$request = null;
            restore_error_handler();
            error_reporting($reporting);
            while (ob_get_level() > $buffers) {
                ob_end_clean();
            }
        }

        return $request->method === 'HEAD'
            ? new Response($response->status, '', $response->headers)
            : $response;
    }

    private function respond(Request $request): Response
    {
        if (!in_array($request->method, ['GET', 'HEAD', 'POST'], true)) {
            return $this->plain(405, 'Method not allowed', ['Allow' => 'GET, HEAD, POST']);
        }

        $match = $this->router->match($request->path);
        if ($match?->redirect !== null) {
            $query = http_build_query($request->query);

            // 308 makes the browser send a form again; after 301 it would follow with an empty GET.
            $status = $request->method === 'POST' ? 308 : 301;

            return new Response($status, '', ['Location' => $match->redirect . ($query === '' ? '' : "?$query")]);
        }
        $page = $match?->value;
        $props = $this->existing($match, $this->url($request));
        if ($props === null) {
            return $this->notFound($request->method === 'POST');
        }

        $post = $request->method === 'POST';
        if ($post && !$this->sameOrigin($request)) {
            return $this->plain(403, 'Cross-site request refused', self::NEVER_CACHE);
        }
        if ($post && !method_exists($page, 'submit')) {
            return $this->plain(405, 'Method not allowed', ['Allow' => 'GET, HEAD']);
        }

        $limit = $this->site['spam'] ?? Spam::LIMIT;
        if ($post && $limit !== false) {
            if ($request->input(Spam::FIELD) !== '') {
                // A robot is told it worked, so that it does not try another way. The log is for the owner.
                error_log("Spam: dropped a post to {$request->path} with the hidden field filled");
                return new Response(303, '', ['Location' => '/' . ltrim($request->path, '/\\')] + self::NEVER_CACHE);
            }
            if (!Spam::allows($request->ip(), $limit)) {
                return $this->plain(429, 'Too many tries. Please wait ten minutes.', ['Retry-After' => '600'] + self::NEVER_CACHE);
            }
            $request = $request->without(Spam::FIELD);
        }

        $status = 200;
        $private = $post || $page::DYNAMIC;
        Context::$request = $private ? $request : null;
        $submit = !$post ? null : static function (object $instance) use ($request, &$status): void {
            try {
                $instance->submit($request);
            } catch (Invalid $e) {
                $instance->__errors = $e->errors;
                // Only text: an array sent by a visitor must not break the form that prints it back.
                $instance->__old = array_filter($request->post, is_string(...));
                $status = $e->status;

                return;
            }
            throw new \LogicException('submit() must end with redirect() or invalid()');
        };

        try {
            $html = $this->render($page, $props, $submit, $this->url($request));
        } catch (NotFound) {
            // Another visitor may get a page here, so a shared cache must not keep this 404.
            return $this->notFound($private);
        } catch (Redirect $e) {
            // 303 makes the browser follow a form post with a GET.
            return new Response($post ? 303 : 302, '', ['Location' => $e->url] + ($private ? self::NEVER_CACHE : []));
        }

        return $this->html($status, $html, $private ? self::NEVER_CACHE : []);
    }

    private function render(string $page, array $params = [], ?\Closure $afterLoad = null, ?string $path = null): string
    {
        $layout = $this->layouts[$page::LAYOUT]
            ?? throw new \LogicException('No layout named ' . $page::LAYOUT);

        $html = (new Renderer($this->images, $this->site, $this->debug ? null : $this->log, $this->modules))
            ->page($page, $layout, $params, afterLoad: $afterLoad, path: $path, parents: $path === null ? [] : $this->parents($path));

        return ($this->site['spam'] ?? null) === false ? $html : Spam::trap($html);
    }

    /** @return ?array<string, int|string> the props of the page at this address; null: there is none */
    private function existing(?RouteMatch $match, string $url): ?array
    {
        $page = $match?->value;
        if ($page === null || $match->redirect !== null || (isset($this->paths[$page]) && !in_array($url, $this->paths[$page], true))) {
            return null;
        }

        return $this->props($page, $match->params);
    }

    /** @return list<string> the pages above this one that exist */
    private function parents(string $path): array
    {
        $found = [];
        $url = '';
        foreach (array_slice(explode('/', rtrim($path, '/')), 0, -1) as $segment) {
            $url .= $segment === '' ? '' : "/$segment";
            $at = $url === '' ? '/' : $url;
            $match = $this->router->match(Escape::path($at));
            // A dynamic [param] page decides in load() whether it is there, so it is not linked to.
            if ($this->existing($match, $at) !== null && !($match->params && $match->value::DYNAMIC)) {
                $found[] = $at;
            }
        }

        return $found;
    }

    private function notFound(bool $private = false): Response
    {
        $headers = $private ? self::NEVER_CACHE : [];
        // The 404 page is its own page: a static one must not see the request of the page that gave up.
        Context::$request = null;
        if ($this->notFoundPage !== null) {
            try {
                return $this->html(404, $this->render($this->notFoundPage), $headers);
            } catch (NotFound) {
                // The 404 page itself gave up; fall through to plain text.
            }
        }

        return $this->plain(404, 'Not found', $headers);
    }

    /**
     * URL parts are text; an int prop takes only a number written the one usual way.
     * @return ?array<string, int|string> null when the URL does not fit the page
     */
    private function props(string $page, array $params): ?array
    {
        foreach ($params as $name => $value) {
            if (in_array($page::PROPS[$name] ?? null, ['int', '?int'], true)) {
                if ((string) (int) $value !== $value) {
                    return null;
                }
                $params[$name] = (int) $value;
            }
        }

        return $params;
    }

    /** The decoded path, as paths() writes it. */
    private function url(Request $request): string
    {
        return rawurldecode($request->path);
    }

    private function sameOrigin(Request $request): bool
    {
        if (($request->headers['sec-fetch-site'] ?? null) === 'same-origin') {
            return true;
        }
        $origin = static function (string $url): ?string {
            $parts = parse_url($url);

            return isset($parts['scheme'], $parts['host'])
                ? strtolower("{$parts['scheme']}://{$parts['host']}" . (isset($parts['port']) ? ":{$parts['port']}" : ''))
                : null;
        };
        $sent = $origin($request->headers['origin'] ?? '');

        return $sent !== null && $sent === $origin($this->siteUrl);
    }

    private function html(int $status, string $body, array $headers): Response
    {
        return new Response($status, $body, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    private function plain(int $status, string $message, array $headers = [], string $detail = ''): Response
    {
        return $this->html($status, "<!doctype html><title>$message</title><h1>$message</h1>$detail", $headers);
    }
}
