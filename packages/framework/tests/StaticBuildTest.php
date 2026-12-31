<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;

/** "build --static": plain files for a host that runs no PHP, under a path if 'url' has one. */
final class StaticBuildTest extends SiteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://me.test/proj', 'name' => 'Site', 'image' => '/share.svg'];",
            'client/a.js' => "export const a = 1;\n",
            'components/I.mor' => "<i></i>\n<client>\nimport 'client/a.js';\nexport function mount() {}\n</client>\n",
            'pages/index.mor' => self::HEAD . '<a href="/about">a</a><I />',
            'pages/about.mor' => "<server>\nfunction head(Head \$head): void { \$head->title('A'); \$head->description('A'); }\n</server>\n<a href=\"/\">h</a><a href=\"about\">relative</a><pre>&lt;a href=\"/x\"&gt;</pre>",
            'pages/404.mor' => self::HEAD . '<a href="/">home</a>',
        ]);
    }

    private function codes(array $found): array
    {
        return array_map(fn ($d) => [$d->code, $d->file], $found);
    }

    public function testWritesPlainFilesWithThePathInEveryAddress(): void
    {
        $this->assertSame([], (new Builder($this->root, true))->build());
        $public = "{$this->root}/dist/public";
        foreach (['index.html', 'about/index.html', '404.html', 'sitemap.xml', 'share.svg'] as $file) {
            $this->assertFileExists("$public/$file");
        }
        foreach (['index.php', '.htaccess', '_html', '../private'] as $file) {
            $this->assertFileDoesNotExist("$public/$file");
        }
        $html = file_get_contents("$public/index.html");
        $this->assertStringContainsString('href="/proj/about"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://me.test/proj/">', $html);
        preg_match_all('~(?:src|data-island)="([^"]+)"|"client/a\.js":"([^"]+)"~', $html, $m);
        $scripts = array_filter([...$m[1], ...$m[2]]);
        $this->assertCount(3, $scripts);
        foreach ($scripts as $url) {
            $this->assertStringStartsWith('/proj/_mortise/', $url);
            $this->assertFileExists($public . substr($url, strlen('/proj')));
        }
        $this->assertStringContainsString('&lt;a href=&quot;/x&quot;&gt;', str_replace('"', '&quot;', file_get_contents("$public/about/index.html")));
        $this->assertStringContainsString('href="/proj/"', file_get_contents("$public/404.html"));
    }

    public function testBuildsTwiceAndSwitchesBetweenTheTwoKinds(): void
    {
        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->write(['config/site.php' => "<?php return ['url' => 'https://me.test', 'name' => 'Site', 'image' => '/share.svg'];"]);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertFileExists("{$this->root}/dist/public/index.php");
        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->assertStringContainsString('href="/about"', file_get_contents("{$this->root}/dist/public/index.html"));
    }

    public function testAPageThatNeedsPhpIsRefused(): void
    {
        $head = "function head(Head \$head): void { \$head->title('F'); \$head->description('F'); }";
        $this->write([
            'pages/live.mor' => "<server>\ndynamic;\n$head\n</server>\nx",
            'pages/form.mor' => "<server>\nfunction submit(Request \$r) { redirect('/'); }\n$head\n</server>\nx",
        ]);
        $expected = [['E029', 'pages/form.mor'], ['E029', 'pages/live.mor']];
        $this->assertSame($expected, $this->codes((new Builder($this->root, true))->check()));
        $this->assertSame($expected, $this->codes((new Builder($this->root, true))->build()));
    }

    public function testOnlyAStaticBuildTakesAPath(): void
    {
        $this->assertSame([['E017', 'config/site.php']], $this->codes((new Builder($this->root))->build()));
        $this->assertSame([['E017', 'config/site.php']], $this->codes((new Builder($this->root))->check()));
        $this->assertSame([], (new Builder($this->root))->compileTo("{$this->root}/.mortise-cache/x", 'Mx_'));
    }

    public function testAFileThatWouldReplaceAPageOrShowPhpSourceIsReported(): void
    {
        $this->write(['public/about/index.html' => 'mine', 'pages/about.mor' => self::HEAD . 'x']);
        foreach (['tool.php', 'a.phtml', 'b.phar', 'c.php.bak', 'd.inc'] as $name) {
            $this->write(["public/$name" => '<?php $password = 1;']);
            $this->assertSame([['E017', "public/$name"]], $this->codes((new Builder($this->root, true))->build()), $name);
            unlink("{$this->root}/public/$name");
        }
        $this->assertSame([['E017', 'public/about/index.html']], $this->codes((new Builder($this->root, true))->build()));
        $this->assertSame([['E017', 'public/about/index.html']], $this->codes((new Builder($this->root, true))->check()));
    }

    public function testCheckReadsRelativeLinksFromThePagesFolder(): void
    {
        // Served from /about/, "about" means /about/about.
        $this->assertSame([['E020', 'pages/about.mor']], $this->codes((new Builder($this->root, true))->check()));
    }

    public function testTheWebsiteColoursCodeWithoutChangingOrRunningIt(): void
    {
        $site = dirname(__DIR__, 3) . '/site';
        require_once "$site/app/Site.php";
        $sources = array_map(file_get_contents(...), glob("$site/components/*.mor"));
        foreach ([...$sources, '<p>{$_GET["q"]}</p>', "it's <script>x</script> & 'y'"] as $code) {
            $html = \Site::highlight($code);
            $this->assertSame($code, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
            $this->assertStringNotContainsString('<', preg_replace('~</?span( class="[a-z]")?>~', '', $html));
        }
        $this->assertStringContainsString('<span class="k">const</span>', \Site::highlight('<client>const a = 1;</client>'));
        $this->assertStringNotContainsString('class="k"', \Site::highlight('<p>ready for const</p>'));
        // The arrows of PHP and JavaScript do not end a tag.
        $this->assertStringNotContainsString('class="t"', \Site::highlight('$this->name; (x) => x;'));
        // Too large to split into blocks: still shown, not lost.
        $long = '<client>' . str_repeat('a ', 1_500_000) . '</client>';
        $this->assertSame($long, html_entity_decode(strip_tags(\Site::highlight($long)), ENT_QUOTES | ENT_HTML5));
    }

    public function testTheWebsiteOfTheFrameworkChecksAndBuilds(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('The share picture needs GD.');
        }
        $site = __DIR__ . '/../../../site';
        foreach (['client', 'components', 'pages'] as $folder) {
            exec('rm -rf ' . escapeshellarg("{$this->root}/$folder"));
        }
        foreach (['app', 'components', 'config', 'layouts', 'pages', 'public'] as $folder) {
            exec('cp -r ' . escapeshellarg("$site/$folder") . ' ' . escapeshellarg($this->root));
        }
        $this->assertSame([], $this->codes((new Builder($this->root, true))->check()));
        $this->assertSame([], (new Builder($this->root, true))->build());
        $html = file_get_contents("{$this->root}/dist/public/index.html");
        preg_match_all('~(?:href|src|data-island)="/mortise/([^"#?]*)"~', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $path) {
            $this->assertFileExists("{$this->root}/dist/public/" . ($path === '' ? 'index.html' : $path));
        }
    }
}
