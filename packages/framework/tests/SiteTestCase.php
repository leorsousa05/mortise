<?php
namespace Mortise\Tests;

use PHPUnit\Framework\TestCase;

/** A throwaway project on disk, clean until a test writes something broken into it. */
abstract class SiteTestCase extends TestCase
{
    protected const HEAD = "<server>\n  function head(Head \$head): void { \$head->title(self::class); \$head->description(self::class); }\n</server>\n";

    protected string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mortise-site-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->write([
            'vendor/autoload.php' => '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true)
                . '; spl_autoload_register(function ($c) { $f = dirname(__DIR__) . "/app/$c.php"; if (is_file($f)) require $f; });',
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'Site', 'image' => '/share.svg'];",
            'public/share.svg' => '<svg/>',
            'layouts/main.mor' => '<!doctype html><html lang="en"><head></head><body><a href="/">home</a><slot /></body></html>',
            'pages/index.mor' => self::HEAD . '<p>home</p>',
        ]);
        require_once "{$this->root}/vendor/autoload.php";
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    protected function write(array $files): void
    {
        foreach ($files as $name => $content) {
            is_dir(dirname("{$this->root}/$name")) || mkdir(dirname("{$this->root}/$name"), 0777, true);
            file_put_contents("{$this->root}/$name", $content);
        }
    }
}
