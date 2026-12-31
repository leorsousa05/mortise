<?php
namespace Mortise\Build;

use Mortise\Http\App;
use Mortise\Http\Request;
use Mortise\Http\Response;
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

    private const HIDDEN = '~(^|/)\.(?!well-known/)~';

    public function __construct(private readonly string $root, private readonly string $url) {}

    public function handle(Request $request): Response
    {
        // Another site can point its own name at 127.0.0.1 and read this server through the browser.
        $port = parse_url($this->url, PHP_URL_PORT) ?? 80;
        $host = strtolower($request->headers['host'] ?? '');
        if (!in_array($host, ["127.0.0.1:$port", "localhost:$port", ...($port === 80 ? ['127.0.0.1', 'localhost'] : [])], true)) {
            return new Response(403, "Open the site at {$this->url}", ['Content-Type' => self::TYPES['txt']]);
        }

        $path = rawurldecode($request->path);
        if (!str_starts_with($path, '/_mortise/') && ($file = $this->file("{$this->root}/public", $path))) {
            return $this->send($file);
        }

        [$folder, $problems] = $this->compiled();
        if ($problems) {
            $list = '';
            foreach ($problems as $p) {
                $list .= '<li><b>' . Escape::text("{$p->file}:{$p->line}") . '</b> ' . Escape::text("{$p->code} {$p->message}")
                    . '<br>Fix: ' . Escape::text($p->fix) . '</li>';
            }

            return new Response(500, "<!doctype html><title>Build problems</title><h1>Build problems</h1><ul>$list</ul>", [
                'Content-Type' => self::TYPES['html'], 'Cache-Control' => 'no-store',
            ]);
        }

        if (str_starts_with($path, '/_mortise/')) {
            // Scripts come from this compile, pictures from the cache the build shares.
            $file = $this->file("$folder/public", $path) ?? $this->file("{$this->root}/.mortise-cache", $path);
            if ($file) {
                return $this->send($file);
            }
        }

        App::classes("{$this->root}/app");

        // The host is one of ours, so a form posted to either name passes.
        return (new App("$folder/private"))->kernel(debug: true, url: "http://$host", paths: $this->paths(...))->handle($request);
    }

    /**
     * The built site answers 404 for a value paths() does not list, so this server does too.
     * Asked on each request: paths() reads data that no compile notices changing.
     * @param array<string, class-string> $routes
     * @return array<class-string, list<string>>
     */
    private function paths(array $routes): array
    {
        $known = [];
        foreach ($routes as $pattern => $class) {
            if (!str_contains($pattern, '[') || $class::DYNAMIC || !method_exists($class, 'paths')) {
                continue;
            }
            try {
                $known[$class] = (new Builder($this->root))->urls($pattern, $class::paths(), 'paths()');
            } catch (\Throwable) {
                // "check" says what is wrong with it; the page still renders here.
            }
        }

        return $known;
    }

    /** @return array{string, list<\Mortise\Diagnostic>} the folder for the sources as they are now */
    private function compiled(): array
    {
        $state = '';
        // An upgrade changes what gets compiled, so what the old version left is not reused.
        foreach (Files::all(dirname(__DIR__)) as $file => $path) {
            $state .= "$file " . filemtime($path) . "\n";
        }
        foreach (['client', 'components', 'layouts', 'pages', 'config', 'public'] as $name) {
            foreach (Files::all("{$this->root}/$name") as $file => $path) {
                // Sources by content: a quick edit can keep both size and time. Pictures are too big for that.
                $version = $name === 'public' ? filemtime($path) . ' ' . filesize($path) : hash_file('xxh128', $path);
                $state .= "$name/$file $version\n";
            }
        }
        $id = substr(hash('sha256', $state), 0, 12);
        $folder = "{$this->root}/.mortise-cache/dev/$id";
        if (is_file("$folder/private/manifest.php")) {
            return [$folder, []];
        }

        Files::delete("{$this->root}/.mortise-cache/dev");
        $problems = (new Builder($this->root))->compileTo($folder, "M{$id}_");
        if ($problems) {
            Files::delete($folder);
        }

        return [$folder, $problems];
    }

    /** A file inside the folder that may be shown: nothing hidden, and no link out. */
    private function file(string $folder, string $path): ?string
    {
        if (preg_match(self::HIDDEN, $path) || str_contains($path, "\0")) {
            return null;
        }
        $file = $folder . rtrim($path, '/');
        if (is_dir($file)) {
            $file .= '/index.html';
        }
        $real = realpath($file);
        $base = realpath($folder);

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
