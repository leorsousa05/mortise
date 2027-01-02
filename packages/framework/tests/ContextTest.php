<?php
namespace Mortise\Tests;

use Mortise\Cli\Project;

/** "mortise context": what a site has, in one call. */
final class ContextTest extends SiteTestCase
{
    private function context(): array
    {
        return (new Project($this->root))->context();
    }

    public function testListsWhatAnAgentWouldOtherwiseOpenFilesFor(): void
    {
        $this->write([
            'src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\ndynamic;\nfunction submit(Request \$request): void { redirect('/'); }\n</Server>\n<p>{\$slug}</p>",
            'src/pages/404.mor' => self::HEAD . '<p>no</p>',
            'src/components/Card.mor' => "<Server>\nprop string \$title;\nprop int \$n = 2;\n</Server>\n<div><slot /><slot name=\"foot\" /></div>",
            'src/layouts/main.mor' => "<Server>\nprop string \$section = 'x';\n</Server>\n<html><body><slot /></body></html>",
            'src/app/Posts.php' => "<?php\nfinal class Posts\n{\n    public const N = 1;\n    public static function all(): array { return array_map(fn (\$a) => \$a, []); }\n    public function find(string \$slug, ?int \$n = null): ?array { return null; }\n    private static function secret(): void {}\n}\nfunction helper(): int { return 1; }\n",
            'src/client/money.js' => "export function money(n) {}\nexport const EUR = 'EUR';\nfunction hidden() {}\n",
            'public/site.css' => 'a{}',
            'public/.env' => 'KEY=1',
            'config/site.php' => "<?php return ['url' => 'https://x.example', 'name' => 'X', 'token' => 'do-not-print'];",
        ]);
        $context = $this->context();

        $this->assertSame(['url' => 'https://x.example', 'name' => 'X'], $context['site']);
        $pages = array_column($context['pages'], null, 'file');
        $this->assertSame(['url' => '/blog/[slug]', 'file' => 'src/pages/blog/[slug].mor', 'layout' => 'main', 'props' => ['string $slug'], 'dynamic' => true, 'form' => true], $pages['src/pages/blog/[slug].mor']);
        $this->assertNull($pages['src/pages/404.mor']['url']);
        $this->assertSame([['name' => 'main', 'file' => 'src/layouts/main.mor', 'props' => ["string \$section = 'x'"], 'slots' => ['default']]], $context['layouts']);
        $this->assertSame([['name' => 'Card', 'file' => 'src/components/Card.mor', 'props' => ['string $title', 'int $n = 2'], 'slots' => ['default', 'foot']]], $context['components']);
        $this->assertSame([['file' => 'src/app/Posts.php', 'declares' => ['final class Posts', 'public static function all(): array', 'public function find(string $slug, ?int $n = null): ?array', 'function helper(): int']]], $context['app']);
        $this->assertSame([['file' => 'src/client/money.js', 'exports' => ['money', 'EUR']]], $context['client']);
        $this->assertContains('site.css', $context['public']);
        $this->assertNotContains('.env', $context['public']);
        $this->assertSame([], $context['problems']);
    }

    public function testABrokenFileIsNamedAndTheRestIsStillListed(): void
    {
        $this->write(['src/pages/bad.mor' => "<Server>\nnope;\n</Server>", 'src/components/Bad.mor' => "<Server>\nnope;\n</Server>", 'config/site.php' => '<?php return [']);
        $context = $this->context();
        $files = array_map(fn ($d) => $d->file, $context['problems']);
        sort($files);
        $this->assertSame(['config/site.php', 'src/components/Bad.mor', 'src/pages/bad.mor'], $files);
        $this->assertContains('src/pages/index.mor', array_column($context['pages'], 'file'));
    }

    public function testABodyIsNeverPrinted(): void
    {
        $this->write(['src/app/A.php' => "<?php\nfinal class A\n{\n    public function open(string \$a {\n        \$password = 'hunter2';\n    }\n}\n"]);
        $context = $this->context();
        $this->assertStringNotContainsString('hunter2', json_encode($context));
        $this->assertSame(['src/app/A.php'], array_map(fn ($d) => $d->file, $context['problems']));
    }

    public function testDeclarationsAsPhpReadsThem(): void
    {
        $this->write(['src/app/A.php' => "<?php\nnamespace Shop;\n\nuse function strlen;\n\nfinal class A\n{\n    public function list(/* a note */ int \$n): array\n    {\n        \$o = new class { public function inner(): void {} };\n        return [];\n    }\n}\n"]);
        $this->assertSame(['namespace Shop', 'final class A', 'public function list( int $n): array'], $this->context()['app'][0]['declares']);
    }

    public function testEveryFormOfExport(): void
    {
        $this->write(['src/client/a.js' => "// export function old() {}\n/*\nexport const gone = 1;\n*/\nexport var v = 1;\nexport function *gen() {}\nconst a = 1, b = 2;\nexport { a, b as c };\nexport default a;\n"]);
        $this->assertSame(['v', 'gen', 'a', 'c', 'default'], $this->context()['client'][0]['exports']);
    }

    public function testClashesAndUnreadableFilesAreProblems(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows makes no link to nothing');
        }
        $this->write([
            'src/components/Card.mor' => '<p></p>', 'src/components/form/Card.mor' => '<p></p>',
            'src/pages/blog.mor' => self::HEAD . '<p></p>', 'src/pages/blog/index.mor' => self::HEAD . '<p></p>',
        ]);
        symlink('/nowhere', "{$this->root}/src/pages/gone.mor");
        $files = array_map(fn ($d) => $d->file, $this->context()['problems']);
        sort($files);
        $this->assertSame(['src/components/form/Card.mor', 'src/pages/blog/index.mor', 'src/pages/gone.mor'], $files);
    }

    public function testAConfigThatStopsPhpStillAnswersInJson(): void
    {
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write([
            'run.php' => "<?php \$_composer_autoload_path = " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require $bin;",
            'config/site.php' => "<?php echo 'SECRET'; exit;",
        ]);
        $process = proc_open([PHP_BINARY, 'run.php', 'context'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        $out = stream_get_contents($pipes[1]);
        $this->assertSame(1, proc_close($process));
        $this->assertStringNotContainsString('SECRET', $out);
        $this->assertSame('config/site.php', json_decode($out, true)['problems'][0]['file']);
    }

    public function testTheCommandPrintsOneLineOfJson(): void
    {
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require $bin;"]);
        $process = proc_open([PHP_BINARY, 'run.php', 'context'], [1 => ['pipe', 'w']], $pipes, $this->root);
        $out = stream_get_contents($pipes[1]);
        $this->assertSame(0, proc_close($process));
        $this->assertSame(1, substr_count($out, "\n"));
        $this->assertArrayHasKey('pages', json_decode($out, true));
    }

    public function testRenderTakesAPathThatGitBashRewrote(): void
    {
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require $bin;"]);
        $env = ['MSYSTEM' => 'MINGW64', 'EXEPATH' => 'C:\\Program Files\\Git\\bin'] + getenv();
        $process = proc_open([PHP_BINARY, 'run.php', 'render', 'C:/Program Files/Git/', '--json'], [1 => ['pipe', 'w']], $pipes, $this->root, $env);
        $answer = json_decode(stream_get_contents($pipes[1]), true);
        proc_close($process);

        $this->assertSame(200, $answer['status']);
    }
}
