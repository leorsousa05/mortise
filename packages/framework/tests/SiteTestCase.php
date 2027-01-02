<?php
namespace Mortise\Tests;

use PHPUnit\Framework\TestCase;

/** A throwaway project on disk, clean until a test writes something broken into it. */
abstract class SiteTestCase extends TestCase
{
    protected const HEAD = "<Server>\n  function head(Head \$head): void { \$head->title(self::class); \$head->description(self::class); }\n</Server>\n";

    protected string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mortise-site-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->write([
            'vendor/autoload.php' => '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true)
                . ';',
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'Site', 'image' => '/share.svg'];",
            'public/share.svg' => '<svg/>',
            'src/layouts/main.mor' => '<!doctype html><html lang="en"><head></head><body><a href="/">home</a><slot /></body></html>',
            'src/pages/index.mor' => self::HEAD . '<p>home</p>',
        ]);
        require_once "{$this->root}/vendor/autoload.php";
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @return array{int, string, string} exit code, output and errors of "mortise <arguments>" run in the project */
    protected function command(string ...$arguments): array
    {
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require $bin;"]);
        $process = proc_open([PHP_BINARY, 'run.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $errors];
    }

    protected function write(array $files): void
    {
        foreach ($files as $name => $content) {
            is_dir(dirname("{$this->root}/$name")) || mkdir(dirname("{$this->root}/$name"), 0777, true);
            file_put_contents("{$this->root}/$name", $content);
        }
    }
}
