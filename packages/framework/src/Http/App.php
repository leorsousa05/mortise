<?php
namespace Mortise\Http;

/** The built site: what dist/public/index.php runs. */
final class App
{
    /** @param string $private the folder that holds manifest.php and compiled/ */
    public function __construct(private readonly string $private)
    {
    }

    /** @param ?string $url the site's address, where it is not the one built in */
    public function kernel(bool $debug = false, ?string $url = null): Kernel
    {
        $manifest = require "{$this->private}/manifest.php";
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
            $manifest['paths'],
            $debug,
            images: $manifest['images'],
            site: $manifest['site'],
        );
    }

    public function serve(): void
    {
        $response = $this->kernel()->handle(Request::fromGlobals($_SERVER, $_GET, $_POST));
        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header("$name: $value");
        }
        echo $response->body;
    }
}
