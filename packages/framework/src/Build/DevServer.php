<?php
namespace Mortise\Build;

use Mortise\Http\App;
use Mortise\Http\Request;
use Mortise\Http\Response;
use Mortise\Http\Router;
use Mortise\Runtime\Escape;

/**
 * What "mortise dev" runs for each request: recompiles when a file changed, then answers.
 */
final class DevServer
{
    private const TYPES = [
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'html' => 'text/html; charset=utf-8', 'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml',
        'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
        'woff2' => 'font/woff2', 'woff' => 'font/woff', 'pdf' => 'application/pdf',
    ];

    /** Names that are never published: dot files and folders, except .well-known. */
    public const HIDDEN = '~(^|/)\.(?!well-known/)~';

    public function __construct(private readonly string $root, private readonly string $url) {}

    private const RELOAD = <<<'JS'
        const seen = document.currentScript.dataset.version;
        setTimeout(async function poll() {
            try {
                const answer = await fetch('/_mortise/dev-version');
                if (answer.ok && await answer.text() !== seen) return location.reload();
            } catch {}
            setTimeout(poll, 1000);
        }, 1000);
        JS;

    public function handle(Request $request): Response
    {
        // Reloading the answer to a form would ask to send it again. Files of public/ go out as they are.
        if ($request->method !== 'GET' || self::file("{$this->root}/public", rawurldecode($request->path))) {
            return $this->answer($request);
        }
        // Read before answering: an edit made while the page renders reloads it.
        $version = $this->version();
        $response = $this->answer($request);
        if (!str_starts_with($response->headers['Content-Type'] ?? '', 'text/html')) {
            return $response;
        }
        $script = "<script src=\"/_mortise/dev-reload.js\" data-version=\"$version\" defer></script>";
        $at = strripos($response->body, '</body>');

        return new Response($response->status, substr_replace($response->body, $script, $at === false ? strlen($response->body) : $at, 0), $response->headers);
    }

    private function answer(Request $request): Response
    {
        // Another site can point its own name at 127.0.0.1 and read this server through the browser.
        $port = parse_url($this->url, PHP_URL_PORT) ?? 80;
        $host = strtolower($request->headers['host'] ?? '');
        if (!in_array($host, ["127.0.0.1:$port", "localhost:$port", ...($port === 80 ? ['127.0.0.1', 'localhost'] : [])], true)) {
            return new Response(403, "Open the site at {$this->url}", ['Content-Type' => self::TYPES['txt']]);
        }

        $path = rawurldecode($request->path);
        if ($path === '/_mortise/dev-version') {
            return new Response(200, $this->version(), ['Content-Type' => self::TYPES['txt'], 'Cache-Control' => 'no-store']);
        }
        if ($path === '/_mortise/dev-reload.js') {
            return new Response(200, self::RELOAD, ['Content-Type' => self::TYPES['js'], 'Cache-Control' => 'no-store']);
        }
        if (!str_starts_with($path, '/_mortise/') && ($file = self::file("{$this->root}/public", $path))) {
            return $this->send($file);
        }

        // Held until the request is answered: another "dev" on this project would otherwise delete
        // what is being compiled or read here.
        $cache = "{$this->root}/.mortise";
        is_dir($cache) || @mkdir($cache) || is_dir($cache);
        $lock = fopen("$cache/dev.lock", 'c');
        flock($lock, LOCK_EX);

        [$folder, $problems] = $this->compiled();
        if ($problems) {
            return $this->problems($problems);
        }

        if (str_starts_with($path, '/_mortise/')) {
            // Scripts come from this compile, pictures from the cache the build shares.
            $file = self::file("$folder/public", $path) ?? self::file("{$this->root}/.mortise", $path);
            if ($file) {
                return $this->send($file);
            }
        }

        App::classes("{$this->root}/src/app");

        // The host is one of ours, so a form posted to either name passes.
        $builder = new Builder($this->root);
        $error = null;
        $log = static function (\Throwable $e) use (&$error): void {
            $error = $e;
            error_log((string) $e);
        };
        $response = (new App("$folder/private"))->kernel(debug: true, url: "http://$host", paths: $builder->knownPaths(...), log: $log)->handle($request);
        if (!$error) {
            return $response;
        }
        $manifest = require "$folder/private/manifest.php";
        $router = new Router();
        foreach ($manifest['routes'] as $pattern => $class) {
            $router->add($pattern, $class);
        }
        $page = $manifest['sources'][$router->match($request->path)?->value ?? ''] ?? 'src/pages';

        return $this->problems([$builder->diagnose($error, $manifest['sources'], $page, "$folder/")], (string) $error);
    }

    /** @param list<\Mortise\Diagnostic> $problems */
    private function problems(array $problems, string $trace = ''): Response
    {
        $list = '';
        foreach ($problems as $p) {
            $list .= '<li><b>' . Escape::text("{$p->file}:{$p->line}") . '</b> ' . Escape::text("{$p->code} {$p->message}")
                . '<br>Fix: ' . Escape::text($p->fix) . '</li>';
        }
        $trace = $trace === '' ? '' : '<pre>' . Escape::text($trace) . '</pre>';

        return new Response(500, "<!doctype html><title>Build problems</title><h1>Build problems</h1><ul>$list</ul>$trace", [
            'Content-Type' => self::TYPES['html'], 'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{string, list<\Mortise\Diagnostic>} the folder for the sources as they are now */
    private function compiled(): array
    {
        $state = '';
        // An upgrade changes what gets compiled, so what the old version left is not reused.
        foreach (Files::all(dirname(__DIR__)) as $file => $path) {
            $state .= "$file " . filemtime($path) . "\n";
        }
        $state .= $this->state(['src/client', 'src/components', 'src/layouts', 'src/pages', 'config', 'public']);
        $id = substr(hash('sha256', $state), 0, 12);
        $folder = "{$this->root}/.mortise/dev/$id";
        if (is_file("$folder/private/manifest.php")) {
            return [$folder, []];
        }

        Files::delete("{$this->root}/.mortise/dev");
        $problems = (new Builder($this->root))->compileTo($folder, "M{$id}_");
        if ($problems) {
            Files::delete($folder);
        }

        return [$folder, $problems];
    }

    /** What a page can come from, the classes and data that need no compiling included. */
    private function version(): string
    {
        clearstatcache();

        return substr(hash('sha256', $this->state(['src', 'config', 'public', 'data'])), 0, 12);
    }

    /** @param list<string> $folders */
    private function state(array $folders): string
    {
        $state = '';
        foreach ($folders as $name) {
            foreach (Files::all("{$this->root}/$name") as $file => $path) {
                // Sources by content: a quick edit can keep both size and time. Pictures and data are too big for that.
                $version = $name === 'public' || $name === 'data' ? filemtime($path) . ' ' . filesize($path) : hash_file('xxh128', $path);
                $state .= "$name/$file $version\n";
            }
        }

        return $state;
    }

    /** A file inside the folder that may be shown: nothing hidden, and no link out. */
    public static function file(string $folder, string $path): ?string
    {
        // Windows takes "\" for a separator, so it must count as one here too.
        $path = Files::slashes($path);
        if (preg_match(self::HIDDEN, $path) || str_contains($path, "\0")) {
            return null;
        }
        $file = $folder . rtrim($path, '/');
        if (is_dir($file)) {
            $file .= '/index.html';
        }
        $real = Files::real($file);
        $base = Files::real($folder);

        if ($real === false || $base === false || !is_file($real) || !str_starts_with($real, "$base/")) {
            return null;
        }

        // A link must not be a way to a hidden file.
        return preg_match(self::HIDDEN, substr($real, strlen($base) + 1)) ? null : $real;
    }

    private function send(string $file): Response
    {
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';

        return new Response(200, file_get_contents($file), ['Content-Type' => $type, 'Cache-Control' => 'no-store']);
    }
}
