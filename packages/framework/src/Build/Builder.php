<?php
namespace Mortise\Build;

use Mortise\Runtime\Escape;
use Mortise\Runtime\BadFact;
use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\BlockSplitter;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Compiler\ServerBlock;
use Mortise\Diagnostic;
use Mortise\Http\App;
use Mortise\Live\Emitter as LiveEmitter;
use Mortise\Http\Kernel;
use Mortise\Http\Request;
use Mortise\Http\Router;
use Mortise\Runtime\Islands;

/**
 * Turns a project into dist/public (the web root) and dist/private (beside it).
 * Everything is made in a new folder, which replaces dist/ only when there is nothing to report.
 */
final class Builder
{
    private const OWN = ['index.php', '.htaccess', '_html', '_mortise'];

    /** @var list<Diagnostic> */
    private array $problems = [];
    private string $work;
    /** @var list<array{path: string, title: string, description: string}> the pages a search engine should find; path encoded */
    private array $indexed = [];
    /** @var array<string, string> source file by compiled class */
    private array $sources = [];
    /** @var ?list<string> compiled files still to lint; null: lint each as it is written */
    private ?array $unlinted = null;
    /** @var ?array<string, string> the scripts in src/client/, read once */
    private ?array $shared = null;
    /** True for "check": dynamic pages are rendered too, and nothing is kept. */
    private bool $checking = false;
    /** @var list<array{url: string, file: string, html: string}> */
    private array $rendered = [];
    /** @var array<class-string, list<string>> */
    private array $known = [];
    private Router $router;

    /** The folder a static site is served from, '' at the root of a domain. */
    private string $base = '';
    /** The site's language, and whether any component is live. */
    private string $language = 'en';
    private bool $live = false;
    private bool $fetches = false;

    /** Tenths of a second to wait for another run of this site to finish. */
    public int $patience = 600;

    /** @param bool $static plain files for a host that runs no PHP */
    public function __construct(private readonly string $root, private readonly bool $static = false)
    {
        \Mortise\Runtime\Context::$root = $root;
        App::classes("$root/src/app");
    }

    /** @return list<Diagnostic> empty when dist/ was written */
    public function build(): array
    {
        return $this->guard($this->replaceDist(...));
    }

    /**
     * Compiles the site and renders every page, so it runs the site's code. Writes nothing.
     * @return list<Diagnostic> errors, and warnings (codes starting with W)
     */
    public function check(): array
    {
        $this->checking = true;

        return $this->guard(fn () => $this->inWorkFolder($this->inspect(...)));
    }

    /**
     * Compiles into a folder for "mortise dev", without rendering.
     * @return list<Diagnostic>
     */
    public function compileTo(string $folder, string $prefix): array
    {
        return $this->guard(fn () => $this->compileSite($folder, $prefix));
    }

    /**
     * What one address answers, for "mortise render": a GET, or a POST of these fields. submit() runs for real.
     * @param string $address a path, with its query if it has one
     * @param ?array<string, string> $post
     * @return array{status: ?int, location: ?string, body: string, problems: list<Diagnostic>} status null: the site did not compile
     */
    public function answer(string $address, ?array $post = null): array
    {
        // As the server does: a file in public/ is answered before any page.
        $name = rawurldecode(explode('?', $address, 2)[0]);
        if ($post === null && ($file = DevServer::file("{$this->root}/public", $name))) {
            $body = file_get_contents($file);

            return ['status' => 200, 'location' => null, 'body' => preg_match('//u', $body) ? $body : '(' . strlen($body) . ' bytes, not text)', 'problems' => []];
        }
        if (in_array($name, ['/sitemap.xml', '/robots.txt', '/llms.txt'], true)) {
            $written = new Diagnostic(Code::Build->value, 'dist', 1, ltrim($name, '/') . ' is written by "mortise build", not served before that', 'Run "mortise build" and open the file in dist/public/.');

            return ['status' => null, 'location' => null, 'body' => '', 'problems' => [$written]];
        }
        $response = $error = null;
        $problems = $this->guard(function () use ($address, $post, &$response, &$error): void {
            $this->inWorkFolder(function (string $work, string $id) use ($address, $post, &$response, &$error): void {
                $this->compileSite($work, "M{$id}_");
                if ($this->problems) {
                    return;
                }
                [$path, $query] = [...explode('?', $address, 2), ''];
                parse_str($query, $query);
                // Encoded as a browser would: what is already written as %xx stays.
                $path = preg_replace_callback('~[^A-Za-z0-9._\~/%!$&\'()*+,;=:@-]+~', static fn (array $m) => rawurlencode($m[0]), $path);
                // What "mortise dev" would see, so that a form passes the same-origin test.
                $url = 'http://127.0.0.1:8000';
                $request = new Request($post === null ? 'GET' : 'POST', $path, $query, $post ?? [], ['origin' => $url]);
                App::classes("{$this->root}/src/app");
                $log = static function (\Throwable $e) use (&$error): void {
                    $error = $e;
                };
                $response = (new App("$work/private"))->kernel(debug: true, url: $url, paths: fn (array $routes) => $this->knownPaths($routes, report: true), log: $log)->handle($request);
                if ($error) {
                    // An error that no source line raised is still about the page that was asked for.
                    $router = new Router();
                    foreach ((require "$work/private/manifest.php")['routes'] as $pattern => $class) {
                        $router->add($pattern, $class);
                    }
                    $this->problems[] = $this->diagnose($error, $this->sources, $this->sources[$router->match($path)?->value ?? ''] ?? 'dist', "$work/");
                }
            });
        });

        return [
            'status' => $response?->status,
            'location' => $response?->headers['Location'] ?? null,
            // The page that shows an exception says less than the problem does.
            'body' => $error ? '' : ($response?->body ?? ''),
            'problems' => $problems,
        ];
    }

    /**
     * The addresses of static pages with a [parameter], read now, so that others answer 404 as when built.
     * @param array<string, class-string> $routes
     * @return array<class-string, list<string>>
     */
    public function knownPaths(array $routes, bool $report = false): array
    {
        $known = [];
        foreach ($routes as $pattern => $class) {
            if (!str_contains($pattern, '[') || $class::DYNAMIC || !method_exists($class, 'paths')) {
                continue;
            }
            try {
                $known[$class] = $this->urls($pattern, $class::paths(), 'paths()');
            } catch (\Throwable $e) {
                // For "mortise dev" the page still renders; "render" says what is wrong.
                if ($report) {
                    [$file, $line] = $this->locate($e, $this->sources[$class] ?? 'dist');
                    $this->problem($file, $line, 'paths(): ' . self::message($e));
                }
            }
        }

        return $known;
    }

    private function compileSite(string $folder, string $prefix): void
    {
        // "mortise dev" serves at the root, whatever the path of the published site is.
        $site = $this->site(dev: true);
        mkdir("$folder/private/compiled", 0755, true);
        mkdir("$folder/public/_mortise", 0755, true);
        [$pages, $layouts, $notFound] = $this->compile($prefix, "$folder/private", "$folder/public");
        if (!$this->problems) {
            $this->writeScripts("$folder/public");
            // With the sources, so that an error here can name the file that was written.
            $this->writeManifest("$folder/private", $this->manifest($site, $pages, $layouts, $notFound) + ['sources' => $this->sources]);
        }
    }

    /** @return list<Diagnostic> */
    private function guard(\Closure $work): array
    {
        $this->problems = $this->sources = $this->indexed = $this->rendered = $this->known = [];
        $this->shared = null;
        // A warning means something was not read or written: the build must not call that done.
        $reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            // Silenced with @.
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING | E_NOTICE | E_USER_WARNING);
        try {
            $work();
        } catch (CompileError $e) {
            array_push($this->problems, ...$e->diagnostics);
        } catch (\Throwable $e) {
            [$file, $line] = $this->locate($e, 'dist');
            $this->problem($file, $line, $e->getMessage());
        } finally {
            restore_error_handler();
            error_reporting($reporting);
        }

        return $this->problems;
    }

    private function replaceDist(): void
    {
        $dist = "{$this->root}/dist";
        // It is deleted and replaced, so it has to be ours.
        if (Files::isLink($dist) || (file_exists($dist) && !is_file("$dist/private/manifest.php") && !is_file("$dist/.static") && (!is_dir($dist) || count(scandir($dist)) > 2))) {
            $this->problem('dist', 1, 'dist/ is a link or was not made by mortise; move it away');

            return;
        }

        $this->inWorkFolder(function (string $work, string $id) use ($dist): void {
            $this->assemble($id);
            if ($this->problems) {
                return;
            }
            $old = "{$this->root}/dist.old-$id";
            file_exists($dist) && Files::move($dist, $old);
            try {
                Files::move($work, $dist);
            } catch (\Throwable $e) {
                file_exists($old) && Files::move($old, $dist);
                throw $e;
            }
            // What visitors sent to the built site goes on to the new one. A static one has no
            // private place for it, so the old folder stays.
            $kept = "$old/private/storage";
            if (is_dir($kept) && is_dir("$dist/private")) {
                Files::move($kept, "$dist/private/storage");
            }
            // The new site is in place; a leftover is not worth failing for.
            is_dir($kept) || @Files::delete($old);
        });
    }

    /** One build or check at a time, each in a folder of its own that is removed afterwards. */
    private function inWorkFolder(\Closure $use): void
    {
        // Released when the handle goes out of scope.
        is_dir("{$this->root}/.mortise") || mkdir("{$this->root}/.mortise");
        $lock = fopen("{$this->root}/.mortise/lock", 'c');
        // Agents run commands side by side, so this one waits its turn.
        for ($waited = 0; !flock($lock, LOCK_EX | LOCK_NB); $waited++) {
            if ($waited >= $this->patience) {
                $this->problem('dist', 1, 'Another check, build or render of this site has not finished; stop it and run this again');

                return;
            }
            usleep(100_000);
        }

        $id = bin2hex(random_bytes(5));
        $this->work = $work = "{$this->root}/dist.new-$id";
        // If PHP stops halfway (exit, a fatal error), "finally" does not run.
        register_shutdown_function(static fn () => Files::delete($work));
        try {
            $use($work, $id);
        } finally {
            Files::delete($work);
        }
    }

    private function inspect(string $work, string $id): void
    {
        $site = $this->site();
        mkdir("$work/private/compiled", 0755, true);
        mkdir("$work/public/_mortise", 0755, true);
        $this->assets();
        [$pages, $layouts, $notFound] = $this->compile("M{$id}_", "$work/private", "$work/public");
        // Also when some file did not compile: the others are read anyway, to say all there is at once.
        $compiled = [];
        foreach ($this->sources as $class => $file) {
            $compiled["$work/private/compiled/$class.php"] = $file;
        }
        App::classes("{$this->root}/src/app");
        array_push($this->problems, ...Checks::missingFunctions($compiled));
        array_push($this->problems, ...Checks::ownPaths($this->files('src/app', '.php'), $compiled));
        foreach ($this->shared() as $file => $code) {
            if ($wrong = Checks::javascript($code)) {
                $this->problem("src/$file", $wrong[0], $wrong[1], Code::BadClient);
            }
        }
        if ($this->problems) {
            return;
        }
        $this->render($pages, $this->manifest($site, $pages, $layouts, $notFound), null);

        $sources = [...$this->files('src/layouts'), ...$this->files('src/components'), ...$this->files('src/pages')];
        $checks = new Checks($this->root, $site, $sources, $this->router ?? new Router(), $this->known, $this->shared(), $this->static);
        array_push($this->problems, ...$checks->run($this->rendered));
        // New projects ignore it; one made before mail() does not.
        if (is_file("{$this->root}/config/mail.php") && !str_contains((string) @file_get_contents("{$this->root}/.gitignore"), 'mail.php')) {
            $this->problem('.gitignore', 1, 'config/mail.php is not ignored by git', Code::MailNotIgnored);
        }
    }

    private function manifest(array $site, array $pages, array $layouts, ?string $notFound): array
    {
        $images = ImageOptimizer::optimize("{$this->root}/public", "{$this->root}/.mortise");
        foreach (['image', 'logo'] as $key) {
            if ($site[$key] !== null && !isset($images[$site[$key]])) {
                $this->problem('config/site.php', 1, "'$key' is not a picture in public/; write it like /share.jpg");
            }
        }

        return [
            'client' => array_map(fn (string $url) => $this->base . $url, $this->sharedUrls()),
            'site' => $site,
            'routes' => array_map(fn (array $page) => $page['class'], $pages),
            'layouts' => $layouts,
            'notFound' => $notFound,
            'paths' => [],
            'images' => $images,
        ];
    }

    /** @return array<string, string> address by the name an island imports, such as client/money.js */
    private function sharedUrls(): array
    {
        $urls = [];
        foreach ($this->shared() as $file => $code) {
            $urls[$file] = Islands::url($file, $code);
        }

        return $urls;
    }

    /** The runtime, and the shared files as they are written. */
    private function writeScripts(string $public): void
    {
        file_put_contents($public . Islands::runtimeUrl(), Islands::runtimeSource());
        foreach ($this->shared() as $file => $code) {
            file_put_contents($public . Islands::url($file, $code), $code);
        }
        // Only a site with a live component gets these.
        if ($this->live) {
            foreach (['ops.js' => LiveEmitter::opsSource(), 'live.js' => LiveEmitter::runtimeSource()] + ($this->fetches ? ['fetch.js' => LiveEmitter::fetchSource()] : []) as $file => $code) {
                file_put_contents($public . Islands::url($file, $code), $code);
            }
        }
    }

    private function writeManifest(string $private, array $manifest): void
    {
        file_put_contents("$private/manifest.php", '<?php return ' . var_export($manifest, true) . ';');
    }

    private function assemble(string $id): void
    {
        $site = $this->site();
        $public = "{$this->work}/public";
        $private = "{$this->work}/private";
        mkdir("$private/compiled", 0755, true);
        mkdir("$public/_mortise", 0755, true);

        $assets = $this->assets();

        [$pages, $layouts, $notFound] = $this->compile("M{$id}_", $private, $public);
        if ($this->problems) {
            return;
        }

        $manifest = $this->manifest($site, $pages, $layouts, $notFound);
        $images = $manifest['images'];
        $manifest['paths'] = $this->render($pages, $manifest, $this->static ? $public : "$public/_html/$id");
        if ($this->problems) {
            return;
        }

        foreach ($assets as $name => $path) {
            // Pages of a static site share the folder with these files.
            if ($this->static && file_exists("$public/$name")) {
                $this->problem("public/$name", 1, "public/$name takes the place of a page; remove or rename it");

                return;
            }
            Files::copy($path, "$public/$name");
            // url(/bg.svg) must find the folder the site is served from, as the addresses in the HTML do.
            if ($this->base !== '' && str_ends_with(strtolower($name), '.css')) {
                // One already written with the folder, by hand, is not given it twice.
                $css = BasePath::css(file_get_contents($path), $this->base);
                file_put_contents("$public/$name", str_replace("{$this->base}{$this->base}/", "{$this->base}/", $css));
            }
        }
        foreach ($images as $image) {
            foreach ($image['variants'] as $variant) {
                Files::copy("{$this->root}/.mortise$variant", $public . $variant);
            }
        }
        $this->writeSitemap($site['url'], $public);
        $this->writeLlms($site, $public);
        $this->writeScripts($public);
        if ($this->static) {
            Files::delete($private);
            // Marks dist/ as ours, outside what gets published.
            file_put_contents("{$this->work}/.static", '');

            return;
        }
        $resources = __DIR__ . '/../../resources';
        copy("$resources/index.php", "$public/index.php");
        file_put_contents("$public/.htaccess", str_replace('{build}', $id, file_get_contents("$resources/htaccess")));

        // data/ is what src/app/ reads: left behind, a page that works here fails on the host.
        foreach ($this->publishable('data') as $name => $path) {
            Files::copy($path, "$private/data/$name");
        }
        foreach (['src/app', 'config'] as $folder) {
            foreach (Files::all("{$this->root}/$folder") as $name => $path) {
                // A .env left beside the code must not travel to the host.
                if (!preg_match(DevServer::HIDDEN, $name) && !str_starts_with(basename((string) Files::real($path)), '.')) {
                    Files::copy($path, "$private/$folder/$name");
                }
            }
        }
        // Installed packages can be links to their working folders.
        Files::copy("{$this->root}/vendor", "$private/vendor", true);
        // In case the two folders are uploaded into the web root by mistake.
        file_put_contents("$private/.htaccess", "Require all denied\n");
        $this->writeManifest($private, $manifest);
    }

    /** @return array<string, string> what goes from public/ to the web root, path by name */
    private function assets(): array
    {
        foreach (self::OWN as $name) {
            if (file_exists("{$this->root}/public/$name")) {
                $this->problem("public/$name", 1, "public/$name is written by the build; remove yours");
            }
        }

        $assets = $this->publishable('public');
        if ($this->static) {
            // A host without PHP would hand out the source.
            foreach (array_keys($assets) as $name) {
                // Also the backups and the other names PHP files go by.
                if (preg_match('/\.(php\d?|phps|phtml|phar|inc)([.~].*)?$|\.php~$/i', $name)) {
                    $this->problem("public/$name", 1, "public/$name would be shown as text by a static host; remove it");
                }
            }
        }

        return $assets;
    }

    /** @return array<string, string> the scripts in src/client/, code by file */
    private function shared(): array
    {
        if ($this->shared === null) {
            $this->shared = [];
            foreach ($this->publishable('src/client') as $name => $path) {
                if (str_ends_with($name, '.js')) {
                    $this->shared["client/$name"] = file_get_contents($path);
                }
            }
        }

        return $this->shared;
    }

    /**
     * The files of a folder that visitors may see: no hidden ones, except .well-known.
     * A link that leads anywhere else would publish it, so it is reported.
     * @return array<string, string> path by name
     */
    private function publishable(string $folder): array
    {
        $root = "{$this->root}/$folder";
        $hidden = DevServer::HIDDEN;
        $found = [];
        foreach (Files::all($root) as $name => $path) {
            if (preg_match($hidden, $name)) {
                continue;
            }
            $real = (string) Files::real($path);
            $base = Files::real($root) . '/';
            if (!str_starts_with($real, $base) || preg_match($hidden, substr($real, strlen($base)))) {
                $this->problem("$folder/$name", 1, "$folder/$name links outside $folder/ or to a hidden file; copy the file there instead");
                continue;
            }
            $found[$name] = $path;
        }

        return $found;
    }

    /** @return array{url: string, name: ?string, language: ?string, image: ?string, logo: ?string} url without a trailing slash */
    private function site(bool $dev = false): array
    {
        $site = ['url' => '', 'name' => null, 'language' => null, 'image' => null, 'logo' => null];
        $file = "{$this->root}/config/site.php";
        try {
            $config = is_file($file) ? require $file : null;
        } catch (\Throwable $e) {
            $this->problem('config/site.php', $e->getLine(), $e->getMessage());

            return $site;
        }
        $url = is_array($config) ? $config['url'] ?? null : null;
        if (!is_string($url) || !preg_match('~^https?://[^/?#\s]+((?:/[\w-][\w.\~-]*)*)/?$~D', $url, $parts)) {
            $this->problem('config/site.php', 1, "config/site.php must return ['url' => 'https://your-site.example']");

            return $site;
        }
        if ($parts[1] !== '' && !$this->static && !$dev) {
            $this->problem('config/site.php', 1, "'url' has a path ({$parts[1]}), which only a static site can have: add --static");

            return $site;
        }
        $this->base = $this->static ? $parts[1] : '';
        $site['url'] = rtrim($url, '/');

        foreach (['name', 'language', 'image', 'logo'] as $key) {
            $value = $config[$key] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            if (!is_string($value)) {
                $this->problem('config/site.php', 1, "'$key' in config/site.php must be text");
            } elseif ($key === 'language' && !preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/iD', $value)) {
                $this->problem('config/site.php', 1, "'language' in config/site.php must look like en or pt-BR");
            } else {
                $site[$key] = $value;
            }
        }
        $this->language = $site['language'] ?? 'en';
        // Posts from one address in ten minutes; false: no spam protection.
        if (isset($config['spam'])) {
            if ($config['spam'] === false || (is_int($config['spam']) && $config['spam'] > 0)) {
                $site['spam'] = $config['spam'];
            } else {
                $this->problem('config/site.php', 1, "'spam' in config/site.php must be false or a number of posts, such as 20");
            }
        }

        return $site;
    }

    /**
     * @return array{array<string, array{class: string, file: string, server: ServerBlock}>, array<string, string>, ?string}
     *     pages by URL pattern, layout classes by name, the 404 page
     */
    private function compile(string $prefix, string $private, string $public): array
    {
        // One "php -l" for many files: a process for each takes most of a rebuild.
        $before = [$this->problems, $this->sources];
        $this->unlinted = [];
        $compiled = $this->compileEach($prefix, $private, $public);
        // Not all at once: Windows limits the length of a command.
        foreach (array_chunk($this->unlinted, 50) as $paths) {
            if ($this->lintFailure(...$paths) !== null) {
                // Something does not compile: once more, file by file, to name it and leave it out.
                [$this->problems, $this->sources] = $before;
                $this->unlinted = null;

                return $this->compileEach($prefix, $private, $public);
            }
        }

        return $compiled;
    }

    private function compileEach(string $prefix, string $private, string $public): array
    {
        $map = new ComponentMap($prefix);
        $components = $this->files('src/components');
        foreach ($components as $file => $source) {
            $this->attempt(fn () => $map->add(basename($file, '.mor'), $file, $source));
        }
        $compiler = new Compiler($map, $this->language);

        $layouts = [];
        foreach ($this->files('src/layouts') as $file => $source) {
            $class = $prefix . 'L_' . count($layouts);
            $this->emit($compiler, $source, $file, $class, false, $private, $public);
            $name = basename($file, '.mor');
            if (isset($layouts[$name])) {
                $this->problem($file, 1, "Layout name '$name' is taken", Code::ReservedName);
            }
            $layouts[$name] ??= $class;
        }
        foreach ($components as $file => $source) {
            $this->emit($compiler, $source, $file, $map->className(basename($file, '.mor')), false, $private, $public);
        }

        $pages = [];
        $notFound = null;
        $router = new Router();
        $count = 0;
        foreach ($this->files('src/pages') as $file => $source) {
            // Not count($pages): the 404 page takes a number without joining them.
            $class = $prefix . 'P_' . ++$count;
            if (!preg_match('~^src/pages/((\[\w+\]|[\p{L}\p{M}\p{N}_-]+)(/|\.mor$))+$~Du', $file)) {
                $this->problem($file, 1, 'A page file or folder name is letters, numbers, _ and -, or [name]');
                continue;
            }
            if (!$this->emit($compiler, $source, $file, $class, true, $private, $public)) {
                continue;
            }
            $blocks = BlockSplitter::split($source, $file);
            $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
            if ($this->static) {
                $needs = $server->dynamic ? [$blocks->serverLine, 'is dynamic'] : null;
                foreach ($server->methods as $method) {
                    if (strcasecmp($method->name, 'submit') === 0) {
                        $needs = [$method->line, 'has submit()'];
                    }
                }
                if ($needs) {
                    $this->problems[] = new Diagnostic(Code::NotStatic->value, $file, $needs[0], "The page {$needs[1]}, which needs PHP on the host", Code::NotStatic->fix());
                }
            }
            if (!isset($layouts[$server->layout ?? 'main'])) {
                $this->problem($file, 1, 'There is no src/layouts/' . ($server->layout ?? 'main') . '.mor');
            }
            if ($file === 'src/pages/404.mor') {
                $notFound = $class;
                if ($server->dynamic) {
                    $this->problem($file, 1, 'The 404 page cannot be dynamic');
                }
                continue;
            }

            $pattern = Router::pattern(substr($file, strlen('src/pages/')));
            try {
                $router->add($pattern, $class);
            } catch (\InvalidArgumentException $e) {
                $this->problem($file, 1, $e->getMessage());
            }
            $this->checkParameters($file, $pattern, $server);
            $pages[$pattern] = ['class' => $class, 'file' => $file, 'server' => $server];
        }

        return [$pages, $layouts, $notFound];
    }

    private function emit(Compiler $compiler, string $source, string $file, string $class, bool $isPage, string $private, string $public): bool
    {
        return $this->attempt(function () use ($compiler, $source, $file, $class, $isPage, $private, $public): void {
            $path = "$private/compiled/$class.php";
            file_put_contents($path, $compiler->compile($source, $file, $class, $isPage));
            $this->sources[$class] = $file;
            if ($this->unlinted === null) {
                $this->lint($path, $file);
            } else {
                $this->unlinted[] = $path;
            }

            if ($island = Compiler::island($source, $file, $this->language, $compiler->map)) {
                $blocks = BlockSplitter::split($source, $file);
                $this->live = $this->live || $blocks->live !== null;
                $this->fetches = $this->fetches || str_contains($island['code'], 'import { asker }');
                file_put_contents($public . $island['url'], $island['code']);
                if ($this->checking && $blocks->live !== null) {
                    $block = \Mortise\Live\Parser::block($blocks->live, $file, $blocks->liveLine);
                    $this->checkFetched($file, $blocks->liveLine, $block);
                    foreach (\Mortise\Live\Emitter::unseen($block, \Mortise\Compiler\MarkupParser::parse($blocks->markup, $file, true)) as $hidden) {
                        $this->problem($file, $hidden, 'This {#if} starts false, so what is inside is not in the page', Code::HiddenContent);
                    }
                }
                if ($this->checking && ($wrong = Checks::javascript($island['code']))) {
                    // The module is the block without the blank lines it starts with.
                    $client = $blocks->client ?? '';
                    $skipped = substr_count($client, "\n") - substr_count(ltrim($client), "\n");
                    // A generated module has no lines of the source to point at.
                    $line = $blocks->live === null ? $blocks->clientLine + $skipped + $wrong[0] - 1 : $blocks->liveLine;
                    $this->problem($file, $line, $wrong[1], Code::BadClient);
                }
            }
        });
    }

    /** A fetch of a fixed address must find its file, holding what it says. */
    private function checkFetched(string $file, int $line, \Mortise\Live\LiveBlock $block): void
    {
        foreach ($block->fetch as $name => [$address, $shape]) {
            if ($address->type !== 'literal' || !is_string($address->value)) {
                continue;
            }
            $path = 'public' . rawurldecode(strtok($address->value, '?#'));
            if (!is_file("{$this->root}/$path")) {
                $this->problem($file, $line, "There is no $path, which fetch $name reads", Code::BrokenLink);
                continue;
            }
            // A browser skips a byte order mark.
            $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents("{$this->root}/$path")));
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->problem($file, $line, "$path is not JSON, which fetch $name reads", Code::LiveType);
            } elseif (($why = $shape->wrong($data, $name)) !== null) {
                $this->problem($file, $line, "$path does not fit fetch $name: $why", Code::LiveType);
            }
        }
    }

    /** Some code parses but does not compile, such as "$this = 1". PHP itself is the judge. */
    private function lint(string $path, string $file): void
    {
        if (($output = $this->lintFailure($path)) !== null) {
            preg_match('/(?:Fatal|Parse) error:\s*(.*?) in .* on line (\d+)/', $output, $m);
            $this->problem($file, (int) ($m[2] ?? 1), $m[1] ?? trim($output));
            // Never loaded: including it would end the build.
            throw new SkipFile();
        }
    }

    /** What PHP says when one of the files does not compile, or null. */
    private function lintFailure(string ...$paths): ?string
    {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-l', ...$paths], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return proc_close($process) === 0 ? null : $output;
    }

    /** Every parameter needs a prop to land in, and every required prop needs a parameter. */
    private function checkParameters(string $file, string $pattern, ServerBlock $server): void
    {
        preg_match_all('/\[(\w+)\]/', $pattern, $m);
        $declared = array_column($server->props, 'type', 'name');
        foreach ($m[1] as $name) {
            if (!in_array($declared[$name] ?? null, ['string', '?string', 'int', '?int'], true)) {
                $this->problem($file, 1, "[$name] needs `prop string \$$name;` or `prop int \$$name;`");
            }
        }
        foreach ($server->props as $prop) {
            if ($prop->default === null && !in_array($prop->name, $m[1], true)) {
                $this->problem($file, $prop->line, "Page prop \${$prop->name} has no default and no [{$prop->name}] in the file name");
            }
        }
    }

    /**
     * Renders every static page, to a file under $out; "check" passes null and renders dynamic pages too.
     * @return array<string, list<string>> the URLs that exist, by page class, for pages with a parameter
     */
    private function render(array $pages, array $manifest, ?string $out): array
    {
        if ($this->problems) {
            return [];
        }
        foreach ($this->sources as $class => $file) {
            require "{$this->work}/private/compiled/$class.php";
        }
        $this->router = $router = new Router();
        foreach ($manifest['routes'] as $pattern => $class) {
            $router->add($pattern, $class);
        }
        $known = [];
        // Every address first: a page's breadcrumbs depend on which pages are above it.
        $found = [];
        foreach ($pages as $pattern => ['class' => $class, 'file' => $file, 'server' => $server]) {
            if (!str_contains($pattern, '[')) {
                $this->checkShadow($pattern);
            }
            if ($server->dynamic && !$this->checking) {
                continue;
            }
            if ($server->dynamic && str_contains($pattern, '[') && !method_exists($class, 'sample')) {
                $this->problems[] = new Diagnostic(Code::NoSample->value, $file, 1, "$pattern is not rendered: it has no sample()", Code::NoSample->fix());
                continue;
            }
            try {
                $urls = match (true) {
                    !str_contains($pattern, '[') => [$pattern],
                    $server->dynamic => $this->urls($pattern, [$class::sample()], 'sample()'),
                    default => $this->urls($pattern, method_exists($class, 'paths') ? $class::paths() : null, 'paths()'),
                };
            } catch (\Throwable $e) {
                [$at, $line] = $this->locate($e, $file);
                $this->problem($at, $line, self::message($e), $e instanceof BadFact ? Code::BadFact : Code::Build);
                continue;
            }
            if (str_contains($pattern, '[') && !$server->dynamic) {
                $known[$class] = $urls;
            }
            $found[] = [$pattern, $class, $file, $server, $urls];
        }

        $failure = null;
        // Debug, so that a warning while rendering stops the build too.
        $kernel = new Kernel($router, $manifest['layouts'], $manifest['site']['url'], $manifest['notFound'], $known, debug: true,
            log: function (\Throwable $e) use (&$failure) {
                $failure = $e;
            }, images: $manifest['images'], site: $manifest['site'], modules: $manifest['client']);

        foreach ($found as [$pattern, $class, $file, $server, $urls]) {
            foreach ($urls as $url) {
                $failure = null;
                str_contains($pattern, '[') && $this->checkShadow($url);
                $encoded = Escape::path($url);
                if ($router->match($encoded)?->value !== $class) {
                    $this->problem($file, 1, "$url from paths() belongs to another page");
                    continue;
                }
                $response = $kernel->handle(new Request('GET', $encoded));
                // A dynamic page may well answer an empty GET with a redirect or a 404.
                if ($response->status !== 200) {
                    // With values from sample(), though, "not found" means the page was never checked.
                    if (!$server->dynamic || $response->status === 500 || ($response->status === 404 && str_contains($pattern, '['))) {
                        $this->failed($file, $url, $response->status, $failure);
                    }
                    continue;
                }
                $this->checking && $this->rendered[] = ['url' => $url, 'file' => $file, 'html' => $response->body];
                if ($out === null) {
                    continue;
                }
                $folder = $out . rtrim($url, '/');
                is_dir($folder) || mkdir($folder, 0755, true);
                file_put_contents("$folder/index.html", BasePath::add($response->body, $this->base));
                $facts = Checks::facts(Checks::visible($response->body));
                if (!$facts['noindex'] && Checks::isItsOwn($facts['canonical'], $manifest['site']['url'] . $encoded)) {
                    $this->indexed[] = ['path' => $encoded, 'title' => $facts['titles'][0] ?? '', 'description' => $facts['meta']['description'] ?? ''];
                }
            }
        }

        if ($manifest['notFound'] !== null) {
            $failure = null;
            $response = $kernel->handle(new Request('GET', '/__missing__.'));
            if ($response->status !== 404) {
                $this->failed('src/pages/404.mor', '404', 500, $failure);
            } elseif ($this->checking) {
                $this->rendered[] = ['url' => '/404', 'file' => 'src/pages/404.mor', 'html' => $response->body];
            } elseif ($this->static) {
                file_put_contents("$out/404.html", BasePath::add($response->body, $this->base));
            }
        }

        return $this->known = $known;
    }

    /**
     * Written after public/ is copied: a file of your own there is kept.
     * shortcut: one file, which search engines read up to 50,000 URLs; split it when a site gets there.
     */
    private function writeSitemap(string $site, string $public): void
    {
        if (!file_exists("$public/sitemap.xml")) {
            $urls = '';
            foreach ($this->indexed as ['path' => $path]) {
                $urls .= '<url><loc>' . htmlspecialchars($site . $path, ENT_XML1) . "</loc></url>\n";
            }
            file_put_contents("$public/sitemap.xml", '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n$urls</urlset>\n");
        }
        if (!file_exists("$public/robots.txt")) {
            file_put_contents("$public/robots.txt", "User-agent: *\nAllow: /\n\nSitemap: $site/sitemap.xml\n");
        }
    }

    /** llms.txt: the pages of the site as a list, for AI tools. A proposal that not every one of them reads. */
    private function writeLlms(array $site, string $public): void
    {
        if ($site['name'] === null || file_exists("$public/llms.txt")) {
            return;
        }
        // One line each, and no bracket that would end a link's text early.
        $line = fn (string $text) => trim(preg_replace('/\s+/', ' ', $text));
        $text = fn (string $value) => addcslashes($line($value), '\\[]');
        $links = '';
        $summary = '';
        foreach ($this->indexed as ['path' => $path, 'title' => $title, 'description' => $description]) {
            $url = $site['url'] . $path;
            $links .= '- [' . ($title === '' ? $url : $text($title)) . "]($url)" . ($description === '' ? '' : ': ' . $text($description)) . "\n";
            if ($path === '/' && $description !== '') {
                $summary = '> ' . $line($description) . "\n\n";
            }
        }
        file_put_contents("$public/llms.txt", '# ' . $line($site['name']) . "\n\n$summary## Pages\n\n$links");
    }

    /** @return list<string> */
    private function urls(string $pattern, mixed $entries, string $from): array
    {
        if ($entries === null) {
            throw new \LogicException('A static page with a [parameter] needs `static function paths(): array`, or `dynamic;`');
        }
        preg_match_all('/\[(\w+)\]/', $pattern, $m);
        $urls = [];
        foreach ($entries as $values) {
            $url = $pattern;
            foreach ($m[1] as $name) {
                $value = is_array($values) ? $values[$name] ?? null : null;
                if (!(is_string($value) || is_int($value)) || !preg_match('/^[\p{L}\p{M}\p{N}_-]+$/Du', (string) $value)) {
                    throw new \LogicException("$from must give ['$name' => value] with letters, numbers, _ or -");
                }
                $url = str_replace("[$name]", (string) $value, $url);
            }
            $urls[] = $url;
        }

        return $urls;
    }

    private function failed(string $file, string $url, int $status, ?\Throwable $e): void
    {
        if ($e === null) {
            $why = $status === 404 ? 'check the types of the values, and load()' : 'a static page cannot redirect or be missing';
            $this->problem($file, 1, "$url answers $status; $why");

            return;
        }
        $d = $this->diagnose($e, $this->sources, $file);
        $this->problems[] = new Diagnostic($d->code, $d->file, $d->line, "$url: $d->message", $d->fix);
    }

    /**
     * What a page threw while running, as the place to change and what to do there.
     * @param array<string, string> $sources source file by compiled class
     * @param string $otherwise the page that was asked for
     * @param string $folder where the compiled files are, left out of the message
     */
    public function diagnose(\Throwable $e, array $sources, string $otherwise, string $folder = ''): Diagnostic
    {
        [$file, $line] = $this->locate($e, $otherwise, $sources);
        $message = $e::class . ': ' . self::message($e);
        $code = $e instanceof BadFact ? Code::BadFact : Code::PageFailed;
        $fix = match (true) {
            $e instanceof BadFact => $code->fix(),
            (bool) preg_match('/Undefined (array key|offset|variable|property)|on null\b|type null\b|assign null\b/', $message)
                => 'The value is not there: use ?? or isset(), and call notFound() in load() when the address names nothing.',
            $e instanceof \TypeError => 'Pass the type that is asked for; the message names the argument.',
            (bool) preg_match('/undefined (method|function|constant)|not found/i', $message) => 'Use a name that exists; check the spelling.',
            default => $code->fix(),
        };

        // src/app/ classes are not compiled: PHP's own file and line are the ones to open.
        // A wrong argument is the exception: it is fixed where it was passed, not in the class that refused it.
        $passed = $e instanceof \TypeError && preg_match('/, called in (.+?) on line (\d+)/', $e->getMessage(), $from) ? $from : null;
        // Both resolved: the root may be given with short Windows names, PHP's files are not.
        $app = Files::real("{$this->root}/src/app");
        $thrown = (string) Files::real($passed[1] ?? $e->getFile());
        if ($app !== false && str_starts_with($thrown, "$app/")) {
            if (!$passed) {
                $message .= " (called from $file:$line)";
            }
            [$file, $line] = ['src/app' . substr($thrown, strlen($app)), $passed ? (int) $passed[2] : $e->getLine()];
        }

        // A key that the layout's constructor refused can only come from the page's layoutProps().
        $class = $e->getTrace()[0]['class'] ?? '';
        if (str_starts_with($e->getMessage(), 'Unknown prop:') && str_starts_with($sources[$class] ?? '', 'src/layouts/')) {
            $page = is_file("{$this->root}/$otherwise") ? file("{$this->root}/$otherwise") : [];
            $declared = preg_grep('/function\s+layoutProps\b/i', $page);
            [$file, $line] = [$otherwise, $declared ? array_key_first($declared) + 1 : 1];
            $message = "layoutProps() gives a key that {$sources[$class]} has no prop for. " . $e->getMessage();
            $fix = 'Rename the key to a prop of the layout, or declare that prop in the layout.';
        }

        return new Diagnostic($code->value, $file, $line, $folder === '' ? $message : str_replace([$folder, str_replace('/', DIRECTORY_SEPARATOR, $folder)], '', $message), $fix);
    }

    /** A file in public/ with a page's address would be served in its place. */
    private function checkShadow(string $url): void
    {
        if (is_file("{$this->root}/public$url")) {
            $this->problem("public$url", 1, "public$url takes the address of a page; rename one of them");
        }
        // A static site keeps its pages in the same folder, and "dev" answers with the file.
        $page = rtrim($url, '/') . '/index.html';
        if (is_file("{$this->root}/public$page")) {
            $this->problem("public$page", 1, "public$page takes the place of a page; remove or rename it");
        }
    }

    /**
     * The place in a .mor file that an exception came through; compiled files keep the line numbers.
     * @return array{string, int}
     */
    private function locate(\Throwable $e, string $otherwise, ?array $sources = null): array
    {
        $sources ??= $this->sources;
        $found = [];
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $class = basename($frame['file'] ?? '', '.php');
            if (isset($sources[$class])) {
                $found[] = [$sources[$class], $frame['line']];
            }
        }
        // A prop of the wrong type fails in the component's constructor; the fix is where it was passed.
        $first = $e->getTrace()[0] ?? [];
        if ($e instanceof \TypeError && ($first['function'] ?? '') === '__construct' && isset($sources[$first['class'] ?? '']) && isset($found[1])) {
            return $found[1];
        }

        return $found[0] ?? [$otherwise, 1];
    }

    /** @return array<string, string> source by path from the root, for every such file in a folder */
    private function files(string $folder, string $extension = '.mor'): array
    {
        $found = [];
        foreach (Files::all("{$this->root}/$folder") as $name => $path) {
            if (str_ends_with($name, $extension)) {
                $found["$folder/$name"] = file_get_contents($path);
            }
        }

        return $found;
    }

    private function attempt(\Closure $work): bool
    {
        try {
            $work();

            return true;
        } catch (CompileError $e) {
            // A broken live component is also found by each one that holds it.
            foreach ($e->diagnostics as $diagnostic) {
                if (!in_array($diagnostic, $this->problems)) {
                    $this->problems[] = $diagnostic;
                }
            }
        } catch (SkipFile) {
        }

        return false;
    }

    /** PHP names the compiled file in some messages; the line reported is already the source's. */
    private static function message(\Throwable $e): string
    {
        return preg_replace(['/ passed in .+? on line \d+/', '/,? called in .+? on line \d+/'], [' passed', ''], $e->getMessage());
    }

    private function problem(string $file, int $line, string $message, Code $code = Code::Build): void
    {
        $this->problems[] = new Diagnostic($code->value, $file, $line, $message, $code->fix());
    }
}
