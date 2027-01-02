<?php
namespace Mortise\Tests;

use Mortise\Build\DevServer;
use Mortise\Http\Request;
use Mortise\Http\Response;

final class DevServerTest extends SiteTestCase
{
    private function get(string $path, array $query = []): Response
    {
        return (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle(new Request('GET', $path, $query, headers: ['host' => '127.0.0.1:8000']));
    }

    public function testServesPagesAndPicksUpChanges(): void
    {
        $this->assertDirectoryDoesNotExist("{$this->root}/.mortise-cache");
        $this->assertStringContainsString('<p>home</p>', $this->get('/')->body);
        $this->write(['src/pages/index.mor' => self::HEAD . '<p>changed!</p>']);
        clearstatcache();
        $this->assertStringContainsString('<p>changed!</p>', $this->get('/')->body);
        $this->assertCount(1, glob("{$this->root}/.mortise/dev/*"));
        $this->assertSame(404, $this->get('/nope')->status);
    }

    public function testAPageReloadsWhenASourceChanges(): void
    {
        $this->write(['src/app/Note.php' => '<?php // one', 'data/n.json' => '1']);
        $body = $this->get('/')->body;
        $version = $this->get('/_mortise/dev-version')->body;
        $this->assertStringContainsString("<script src=\"/_mortise/dev-reload.js\" data-version=\"$version\" defer></script>", $body);
        $this->assertStringContainsString('location.reload', $this->get('/_mortise/dev-reload.js')->body);
        foreach (['src/pages/index.mor' => self::HEAD . '<p>new</p>', 'src/app/Note.php' => '<?php // two', 'data/n.json' => '22'] as $file => $content) {
            $this->write([$file => $content]);
            clearstatcache();
            $this->assertNotSame($version, $version = $this->get('/_mortise/dev-version')->body, $file);
        }
    }

    public function testTheProblemsPageReloadsTooAndOtherAnswersAreLeftAlone(): void
    {
        $this->write(['src/pages/index.mor' => '<Nope />', 'public/a.css' => 'p{}']);
        $this->assertStringContainsString('dev-reload.js', $this->get('/')->body);
        $this->assertSame('p{}', $this->get('/a.css')->body);
        $this->write(['src/pages/index.mor' => self::HEAD . '<p>ok</p>', 'src/pages/s.mor' => "<Server>dynamic; function submit() { invalid(['a' => 'b']); }</Server>\n<p>form</p>"]);
        $post = new Request('POST', '/s', headers: ['host' => 'localhost:8000', 'origin' => 'http://localhost:8000']);
        // Reloading the answer to a form would ask to send it again.
        $this->assertStringNotContainsString('dev-reload.js', (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle($post)->body);
    }

    public function testWaitsForAnotherServerOfTheSameProject(): void
    {
        $this->get('/');
        $holder = "\$f = fopen('{$this->root}/.mortise/dev.lock', 'c'); flock(\$f, LOCK_EX); echo \"held\\n\"; usleep(700000);";
        $process = proc_open([PHP_BINARY, '-r', $holder], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $start = microtime(true);
        $this->assertSame(200, $this->get('/')->status);
        $this->assertGreaterThan(0.4, microtime(true) - $start);
        proc_close($process);
    }

    public function testAnUpgradedFrameworkCompilesAgain(): void
    {
        $cache = fn () => glob("{$this->root}/.mortise/dev/*");
        $this->get('/');
        $before = $cache();
        $file = dirname(__DIR__) . '/src/Code.php';
        $time = filemtime($file);
        try {
            touch($file, $time + 10);
            clearstatcache();
            $this->assertSame(200, $this->get('/')->status);
            $this->assertNotSame($before, $cache());
        } finally {
            touch($file, $time);
        }
    }

    public function testSeesAnEditThatKeepsSizeAndTime(): void
    {
        $this->write(['src/pages/index.mor' => self::HEAD . '<p>aaa</p>']);
        $this->assertStringContainsString('aaa', $this->get('/')->body);
        $time = filemtime("{$this->root}/src/pages/index.mor");
        $this->write(['src/pages/index.mor' => self::HEAD . '<p>bbb</p>']);
        touch("{$this->root}/src/pages/index.mor", $time);
        clearstatcache();
        $this->assertStringContainsString('bbb', $this->get('/')->body);
    }

    public function testShowsProblemsAndRecovers(): void
    {
        $this->write(['src/pages/index.mor' => "\n<Nope />"]);
        $response = $this->get('/');
        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('src/pages/index.mor:2', $response->body);
        $this->assertStringContainsString('&lt;Nope&gt;', $response->body);

        $this->write(['src/pages/index.mor' => self::HEAD . '<p>fixed</p>']);
        $this->assertStringContainsString('<p>fixed</p>', $this->get('/')->body);
    }

    public function testDynamicPagesAndFormPosts(): void
    {
        $this->write(['src/pages/s.mor' => "<Server>dynamic; function submit() { redirect('/'); }</Server>\n<p>{request()->param('q')}</p>"]);
        $this->assertStringContainsString('<p>x</p>', $this->get('/s', ['q' => 'x'])->body);
        $post = new Request('POST', '/s', headers: ['host' => 'localhost:8000', 'origin' => 'http://localhost:8000']);
        $this->assertSame(303, (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle($post)->status);
    }

    public function testAnAddressPathsDoesNotListIsNotFound(): void
    {
        $this->write([
            'src/app/Posts.php' => '<?php final class DevPosts {}',
            'src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\nstatic function paths(): array { return [['slug' => 'a']]; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>\n<p>{\$slug}</p>",
        ]);
        $this->assertSame(200, $this->get('/blog/a')->status);
        $this->assertSame(404, $this->get('/blog/nope')->status);
    }

    public function testAnswersOnlyToItsOwnAddress(): void
    {
        $this->write(['public/app.css' => 'body{}']);
        foreach (['evil.test:8000', '127.0.0.1:9', 'evil.test', ''] as $host) {
            foreach (['/', '/app.css'] as $path) {
                $request = new Request('GET', $path, headers: ['host' => $host, 'sec-fetch-site' => 'same-origin']);
                $this->assertSame(403, (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle($request)->status, "$host $path");
            }
        }
    }

    public function testServesPublicFilesAndScriptsButNothingElse(): void
    {
        $this->write([
            'public/app.css' => 'body{}', 'public/.env' => 'SECRET', 'public/docs/index.html' => 'manual', 'secret.txt' => 'SECRET',
            'src/components/I.mor' => "<i></i>\n<Client>\nexport function mount() {}\n</Client>\n",
            'src/pages/index.mor' => self::HEAD . '<I client="load" />',
        ]);
        symlink("{$this->root}/secret.txt", "{$this->root}/public/link.txt");
        symlink("{$this->root}/public/.env", "{$this->root}/public/alias.txt");

        $css = $this->get('/app.css');
        $this->assertSame(['body{}', 'text/css; charset=utf-8'], [$css->body, $css->headers['Content-Type']]);
        $this->assertSame('manual', $this->get('/docs/')->body);
        preg_match_all('~/_mortise/[\w.-]+\.js~', $this->get('/')->body, $scripts);
        // The island, the island runtime and the reload script of "dev".
        $this->assertCount(3, array_unique($scripts[0]));
        foreach ($scripts[0] as $url) {
            $this->assertSame([200, 'text/javascript; charset=utf-8'], [$this->get($url)->status, $this->get($url)->headers['Content-Type']]);
        }
        foreach (['/.env', '/alias.txt', '/link.txt', '/../secret.txt', '/%2e%2e/secret.txt', '/_mortise/../../secret.txt', '/..%5Csecret.txt', '/x%5C..%5C.env', '/_mortise/x%5C..%5C..%5C..%5Csecret.txt'] as $path) {
            $this->assertStringNotContainsString('SECRET', $this->get($path)->body, $path);
        }
    }
}
