<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Http\App;
use Mortise\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuilderTest extends TestCase
{
    private const SITE = [
        'config/site.php' => "<?php return ['url' => 'https://site.test'];",
        'src/layouts/main.mor' => '<html><head></head><body><slot /></body></html>',
        'src/components/Hello.mor' => "<Server>prop string \$to;</Server>\n<b>{\$to}</b>\n<Client>\nexport function mount() {}\n</Client>\n",
        'src/pages/index.mor' => '<Hello to={Greeting::word()} />',
        'src/pages/blog/index.mor' => '<p>list</p>',
        'src/pages/blog/[slug].mor' => "<Server>prop string \$slug; static function paths(): array { return [['slug' => 'first'], ['slug' => 'café']]; }</Server>\n<h1>{\$slug}</h1>",
        'src/pages/search.mor' => "<Server>dynamic;</Server>\n<p>{request()->param('q')}</p>",
        'src/pages/404.mor' => '<h1>Lost</h1>',
        'src/app/Greeting.php' => "<?php final class Greeting { public static function word(): string { return 'hi'; } }",
        'public/app.css' => 'body{}',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mortise-build-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        $this->write(self::SITE + [
            'vendor/autoload.php' => "<?php require $autoload;",
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(array $files): void
    {
        foreach ($files as $name => $content) {
            @mkdir(dirname("{$this->root}/$name"), 0777, true);
            file_put_contents("{$this->root}/$name", $content);
        }
    }

    private function build(): array
    {
        // The site's autoloader, as bin/mortise would load it.
        require_once "{$this->root}/vendor/autoload.php";

        return (new Builder($this->root))->build();
    }

    private function html(string $url): string
    {
        $found = glob("{$this->root}/dist/public/_html/*{$url}index.html");
        $this->assertCount(1, $found, $url);

        return file_get_contents($found[0]);
    }

    public function testBuildsPagesAssetsAndAnApp(): void
    {
        $this->assertSame([], $this->build());

        $this->assertStringContainsString('>hi</b>', $this->html('/'));
        $this->assertStringContainsString('<p>list</p>', $this->html('/blog/'));
        $this->assertStringContainsString('<h1>café</h1>', $this->html('/blog/café/'));
        $this->assertSame([], glob("{$this->root}/dist/public/_html/*/search/index.html"));
        $this->assertFileExists("{$this->root}/dist/public/app.css");
        $this->assertCount(1, glob("{$this->root}/dist/public/_mortise/runtime-*.js"));
        $this->assertCount(1, glob("{$this->root}/dist/public/_mortise/hello-*.js"));
        $this->assertStringContainsString('denied', file_get_contents("{$this->root}/dist/private/.htaccess"));

        $app = new App("{$this->root}/dist/private");
        $this->assertStringContainsString('<p>&lt;x&gt;</p>', $app->kernel()->handle(new Request('GET', '/search', ['q' => '<x>']))->body);
        $this->assertSame(404, $app->kernel()->handle(new Request('GET', '/blog/other'))->status);
        $this->assertStringContainsString('<h1>Lost</h1>', $app->kernel()->handle(new Request('GET', '/nope'))->body);
    }

    public function testWritesSitemapAndRobots(): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test/'];",
            'src/pages/hidden.mor' => "<Server>function head(Head \$head): void { \$head->meta('robots', 'noindex, follow'); }</Server>\n<p></p>",
        ]);
        $this->assertSame([], $this->build());

        $sitemap = simplexml_load_file("{$this->root}/dist/public/sitemap.xml");
        $urls = [];
        foreach ($sitemap->url as $url) {
            $urls[] = (string) $url->loc;
        }
        sort($urls);
        // Not the dynamic, 404 or noindex pages.
        $this->assertSame([
            'https://site.test/', 'https://site.test/blog', 'https://site.test/blog/caf%C3%A9', 'https://site.test/blog/first',
        ], $urls);
        $this->assertSame("User-agent: *\nAllow: /\n\nSitemap: https://site.test/sitemap.xml\n", file_get_contents("{$this->root}/dist/public/robots.txt"));
    }

    public function testSiteFactsReachTheBuiltSite(): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test/', 'name' => 'Café & Co', 'language' => 'pt-BR', 'image' => '/share.svg', 'logo' => ''];",
            'public/share.svg' => '<svg/>',
        ]);
        $this->assertSame([], $this->build());
        $this->assertSame(
            ['url' => 'https://site.test', 'name' => 'Café & Co', 'language' => 'pt-BR', 'image' => '/share.svg', 'logo' => null],
            (require "{$this->root}/dist/private/manifest.php")['site']
        );
    }

    public function testYourOwnSitemapAndRobotsWin(): void
    {
        $this->write(['public/robots.txt' => 'mine', 'public/sitemap.xml' => '<mine/>']);
        $this->assertSame([], $this->build());
        $this->assertSame('mine', file_get_contents("{$this->root}/dist/public/robots.txt"));
        $this->assertSame('<mine/>', file_get_contents("{$this->root}/dist/public/sitemap.xml"));
    }

    public function testHiddenFilesStayOutOfTheWebRoot(): void
    {
        $this->write([
            'public/.env' => 'SECRET', 'public/.git/config' => 'SECRET', 'public/a/.htaccess' => 'SECRET',
            'public/.well-known/security.txt' => 'ok',
        ]);
        $this->assertSame([], $this->build());
        $out = "{$this->root}/dist/public";
        $this->assertFileDoesNotExist("$out/.env");
        $this->assertFileDoesNotExist("$out/.git");
        $this->assertFileDoesNotExist("$out/a/.htaccess");
        $this->assertFileExists("$out/.well-known/security.txt");
    }

    public static function leaks(): array
    {
        return ['out of public' => ['../config/site.php'], 'to a hidden file' => ['.env']];
    }

    #[DataProvider('leaks')]
    public function testRefusesALinkThatWouldPublishSomethingElse(string $target): void
    {
        $this->write(['public/.env' => 'SECRET']);
        // Absolute: Windows makes no relative link from another folder.
        symlink("{$this->root}/public/$target", "{$this->root}/public/notes.txt");
        $found = $this->build();
        $this->assertSame('public/notes.txt', $found[0]->file ?? null, json_encode($found));
    }

    public static function failures(): array
    {
        $config = fn (string $more) => ['config/site.php' => "<?php return ['url' => 'https://site.test', $more];"];

        return [
            'config is an object' => [['config/site.php' => '<?php return new stdClass;'], 'config/site.php', 1],
            'picture without its slash' => [$config("'image' => 'share.svg'") + ['public/share.svg' => '<svg/>'], 'config/site.php', 1],
            'logo that is not there' => [$config("'logo' => '/gone.png'"), 'config/site.php', 1],
            'language with an underscore' => [$config("'language' => 'pt_BR'"), 'config/site.php', 1],
            'name that is not text' => [$config("'name' => ['x']"), 'config/site.php', 1],
            'page name with a dot' => [['src/pages/my.page.mor' => 'x'], 'src/pages/my.page.mor', 1],
            'page name with a space' => [['src/pages/my page.mor' => '<Server>dynamic;</Server>x'], 'src/pages/my page.mor', 1],
            'config does not parse' => [['config/site.php' => '<?php return ['], 'config/site.php', 1],
            'paths() throws' => [['src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\nstatic function paths(): array {\nthrow new \\Exception('no');\n}</Server>"], 'src/pages/blog/[slug].mor', 4],
            'paths() warns' => [['src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\nstatic function paths(): array {\nreturn [['slug' => []['x'] ?? 'a'], ['slug' => [][0]]];\n}</Server>"], 'src/pages/blog/[slug].mor', 4],
            'a file where a page is' => [['src/pages/about.mor' => 'x', 'public/about' => 'y'], 'public/about', 1],
        ];
    }

    #[DataProvider('failures')]
    public function testReportsOtherFailures(array $files, string $file, int $line): void
    {
        $this->write($files);
        $found = $this->build();
        $this->assertSame([$file, $line], [$found[0]->file ?? null, $found[0]->line ?? null], json_encode($found));
    }

    public function testAnUnreadableFileKeepsTheLastBuild(): void
    {
        $this->assertSame([], $this->build());
        chmod("{$this->root}/public/app.css", 0);
        if (is_readable("{$this->root}/public/app.css")) {
            $this->markTestSkipped('Running as root');
        }
        $this->assertSame('dist', $this->build()[0]->file ?? null);
        $this->assertFileExists("{$this->root}/dist/public/app.css");
        $this->assertSame([], glob("{$this->root}/dist.*"));
    }

    public function testRefusesADistThatIsALink(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows makes no link to nothing');
        }
        symlink('nowhere', "{$this->root}/dist");
        $this->assertSame('dist', $this->build()[0]->file ?? null);
        $this->assertTrue(is_link("{$this->root}/dist"));
    }

    public function testOneBuildAtATime(): void
    {
        mkdir("{$this->root}/.mortise-cache");
        $lock = fopen("{$this->root}/.mortise-cache/lock", 'c');
        flock($lock, LOCK_EX);
        $builder = new \Mortise\Build\Builder($this->root);
        $builder->patience = 2;
        $this->assertStringContainsString('has not finished', $builder->build()[0]->message ?? '');
    }

    public function testLinkedFolderInPublicKeepsEveryName(): void
    {
        $this->write(['public/real/vendor/jq.js' => 'j', 'public/real/tests/a.txt' => 'a']);
        symlink("{$this->root}/public/real", "{$this->root}/public/assets");
        $this->assertSame([], $this->build());
        $this->assertFileExists("{$this->root}/dist/public/assets/vendor/jq.js");
        $this->assertFileExists("{$this->root}/dist/public/assets/tests/a.txt");
    }

    public static function stoppers(): array
    {
        return [
            'exit in load()' => [['src/pages/index.mor' => '<Server>function load() { exit; }</Server>']],
            'fatal error' => [['src/app/Greeting.php' => '<?php interface I { function a(); } final class Greeting implements I { public static function word(): string { return "x"; } }']],
        ];
    }

    #[DataProvider('stoppers')]
    public function testTheCommandReportsWhatStopsPhp(array $files): void
    {
        $this->write($files);
        [$code, $out] = $this->command();
        $this->assertSame(1, $code, $out);
        $this->assertSame('E017', json_decode($out, true)[0]['code'] ?? null, $out);
        $this->assertSame([], glob("{$this->root}/dist*"));
    }

    public function testJsonStaysJsonWhenTheSiteEchoes(): void
    {
        $this->write(['src/pages/blog/[slug].mor' => "<Server>prop string \$slug; static function paths(): array { echo 'dbg'; return []; }</Server>x"]);
        $this->assertSame([0, "[]\n"], $this->command());
    }

    /** @return array{int, string} exit code and standard output of `mortise build --json` */
    private function command(): array
    {
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = __DIR__ . '/vendor/autoload.php'; require $bin;"]);
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $process = proc_open([PHP_BINARY, 'run.php', 'build', '--json'], [1 => ['pipe', 'w'], 2 => $null], $pipes, $this->root);
        $out = stream_get_contents($pipes[1]);

        return [proc_close($process), preg_replace('/^#!.*\n/', '', $out)];
    }

    public static function broken(): array
    {
        return [
            'syntax' => [['src/pages/index.mor' => "\n{\$a"], 'src/pages/index.mor', 2],
            'does not compile' => [['src/pages/index.mor' => "<p></p>\n{\$this = 1}"], 'src/pages/index.mor', 2],
            'void submit returns' => [['src/pages/index.mor' => "<Server>\nfunction submit(): void { return 1; }\n</Server>"], 'src/pages/index.mor', 2],
            'fails while rendering' => [['src/pages/index.mor' => "<p>\n{intdiv(1, 0)}</p>"], 'src/pages/index.mor', 2],
            'warning while rendering' => [['src/pages/index.mor' => "<p>\n{[]['x']}</p>"], 'src/pages/index.mor', 2],
            'request on a static page' => [['src/pages/index.mor' => '{request()->path}'], 'src/pages/index.mor', 1],
            'redirect on a static page' => [['src/pages/index.mor' => "<Server>function load() { redirect('/x'); }</Server>"], 'src/pages/index.mor', 1],
            'no paths()' => [['src/pages/blog/[slug].mor' => '<Server>prop string $slug;</Server>{$slug}'], 'src/pages/blog/[slug].mor', 1],
            'bad path value' => [['src/pages/blog/[slug].mor' => "<Server>prop string \$slug; static function paths(): array { return [['slug' => '../x']]; }</Server>"], 'src/pages/blog/[slug].mor', 1],
            'parameter without prop' => [['src/pages/u/[id].mor' => '<Server>dynamic;</Server>x'], 'src/pages/u/[id].mor', 1],
            'prop without parameter' => [['src/pages/index.mor' => '<Server>prop string $a;</Server>{$a}'], 'src/pages/index.mor', 1],
            'unknown layout' => [['src/pages/index.mor' => '<Server>layout other;</Server>x'], 'src/pages/index.mor', 1],
            'no site url' => [['config/site.php' => '<?php return [];'], 'config/site.php', 1],
            'own index.php' => [['public/index.php' => ''], 'public/index.php', 1],
        ];
    }

    #[DataProvider('broken')]
    public function testReportsProblemsAndKeepsTheLastBuild(array $files, string $file, int $line): void
    {
        $this->assertSame([], $this->build());
        $before = glob("{$this->root}/dist/public/_html/*");
        $this->write($files);

        $found = $this->build();

        $this->assertSame([$file, $line], [$found[0]->file ?? null, $found[0]->line ?? null], json_encode($found));
        $this->assertSame($before, glob("{$this->root}/dist/public/_html/*"));
        $this->assertSame([], glob("{$this->root}/dist.*"));
    }

    public function testNeverDeletesAFolderItDidNotMake(): void
    {
        $this->write(['dist/mine.txt' => 'keep']);
        $this->assertSame('dist', $this->build()[0]->file);
        $this->assertFileExists("{$this->root}/dist/mine.txt");
    }
}
