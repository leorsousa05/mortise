<?php
namespace Mortise\Http;

/** The built site: what dist/public/index.php runs. */
final class App
{
    /** @param string $private the folder that holds manifest.php and compiled/ */
    public function __construct(private readonly string $private)
    {
    }

    /**
     * The site's own classes, found by name: src/app/Shop/Cart.php holds Shop\Cart. Composer's
     * autoloader goes first; this one spares running it again after each new file.
     */
    public static function classes(string $folder): void
    {
        static $known = [];
        if (isset($known[$folder])) {
            return;
        }
        $known[$folder] = true;
        spl_autoload_register(static function (string $class) use ($folder): void {
            // spl_autoload_call() hands over any text, so only a class name may become a path.
            if (preg_match('/^[\w\x80-\xff]+(\\\\[\w\x80-\xff]+)*$/D', $class)
                && is_file($file = "$folder/" . str_replace('\\', '/', $class) . '.php')) {
                require_once $file;
            }
        });
    }

    /**
     * @param ?string $url the site's address, where it is not the one built in
     * @param ?\Closure $paths the addresses of static pages with a [parameter], given the routes, where they are not built in
     */
    public function kernel(bool $debug = false, ?string $url = null, ?\Closure $paths = null, ?\Closure $log = null): Kernel
    {
        $manifest = require "{$this->private}/manifest.php";
        self::classes("{$this->private}/src/app");
        spl_autoload_register(function (string $class): void {
            if (str_starts_with($class, 'M') && is_file($file = "{$this->private}/compiled/$class.php")) {
                require $file;
            }
        });

        $router = new Router();
        foreach ($manifest['routes'] as $pattern => $page) {
            $router->add($pattern, $page);
        }

        return new Kernel(
            $router,
            $manifest['layouts'],
            $url ?? $manifest['site']['url'],
            $manifest['notFound'],
            $paths ? $paths($manifest['routes']) : $manifest['paths'],
            $debug,
            $log,
            images: $manifest['images'],
            site: $manifest['site'], modules: $manifest['client'],
        );
    }

    public function serve(): void
    {
        // Not in kernel(): dev and render call that with a folder in the cache.
        \Mortise\Runtime\Context::$root = $this->private;
        \Mortise\Runtime\Context::$sends = true;
        $response = $this->kernel()->handle(Request::fromGlobals($_SERVER, $_GET, $_POST));
        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header("$name: $value");
        }
        echo $response->body;
    }
}
