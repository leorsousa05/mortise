<?php
namespace Mortise\Tests;

use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Http\Kernel;
use Mortise\Http\Request;
use Mortise\Http\Response;
use Mortise\Http\Router;
use PHPUnit\Framework\TestCase;

final class KernelTest extends TestCase
{
    private const LAYOUT = '<html><head></head><body><slot /></body></html>';

    private const CONTACT = <<<'M'
    <Server>
      function submit(Request $request) {
          $name = $request->post['name'] ?? '';
          if ($name === '') { return invalid(['name' => 'Required']); }
          return redirect('/thanks');
      }
    </Server>
    <form method="post">{$errors['name'] ?? 'no errors'}|<input name="city" value={$old['city'] ?? ''}></form>
    M;

    private static Kernel $kernel;

    public static function setUpBeforeClass(): void
    {
        $map = new ComponentMap('K_');
        $compiler = new Compiler($map);
        $pages = [
            'index' => '<p>home</p>',
            'contact' => self::CONTACT,
            'blog/[slug]' => "<Server>prop string \$slug; function load() { if (\$this->slug === 'gone') { notFound(); } }</Server><h1>{\$slug}</h1>",
            'news/[slug]' => '<Server>prop string $slug;</Server>{$slug}',
            'search' => "<Server>dynamic;</Server><p>{request()->query['q'] ?? ''}</p>",
            'leak' => '<p>{request()->path}</p>',
            'old' => "<Server>function load() { redirect('/new'); }</Server>",
            'boom' => "<Server>function load() { throw new \\RuntimeException('secret detail'); }</Server>",
            'item/[id]' => '<Server>prop int $id;</Server><p>{$id + 1}</p>',
            'careful' => '<Server>function submit(Request $request) { try { redirect("/ok"); } catch (\\Exception $e) { invalid(["x" => "failed"]); } }</Server>',
            'account' => '<Server>dynamic; function load() { notFound(); }</Server>',
            'sloppy' => '<Server>dynamic; function load() { echo "stray"; $a = []; echo $a["missing"]; }</Server><p>ok</p>',
            'dated' => '<Server>dynamic; function load() { trigger_error("gone soon", E_USER_DEPRECATED); }</Server><p>ok</p>',
            'jump' =>"<Server>dynamic; function load() { \$to = request()->param('to'); request()->param('out') ? redirect(\$to, external: true) : redirect(\$to); }</Server>",
            'mute' => '<Server>function submit(Request $request) {}</Server>',
            '404' => '<Server>function load() {}</Server><h1>Lost</h1>',
            'vanish' => '<Server>dynamic; function load() { notFound(); }</Server>',
        ];

        $dir = sys_get_temp_dir() . '/mortise-kernel-' . getmypid();
        @mkdir($dir);
        $router = new Router();
        $classes = [];
        foreach (['layout' => self::LAYOUT] + $pages as $name => $source) {
            $class = 'K_' . preg_replace('/\W/', '_', $name);
            file_put_contents("$dir/$class.php", $compiler->compile($source, "$name.mor", $class, $name !== 'layout'));
            require "$dir/$class.php";
            unlink("$dir/$class.php");
            $classes[$name] = $class;
            if ($name !== 'layout' && $name !== '404') {
                $router->add(Router::pattern("$name.mor"), $class);
            }
        }

        self::$kernel = new Kernel(
            $router,
            ['main' => $classes['layout']],
            'https://site.test',
            $classes['404'],
            paths: [$classes['news/[slug]'] => ['/news/listed']],
            log: fn () => null,
        );
    }

    private static function get(string $path, array $query = []): Response
    {
        return self::$kernel->handle(new Request('GET', $path, $query));
    }

    private static function post(string $path, array $post = [], array $headers = ['sec-fetch-site' => 'same-origin']): Response
    {
        return self::$kernel->handle(new Request('POST', $path, [], $post, $headers));
    }

    public function testRendersPagesInTheirLayout(): void
    {
        $response = self::get('/');
        $this->assertSame([200, '<html><head></head><body><p>home</p></body></html>'], [$response->status, $response->body]);
        $this->assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
        $this->assertArrayNotHasKey('Cache-Control', $response->headers);
        $this->assertStringContainsString('<h1>abc</h1>', self::get('/blog/abc')->body);
        $this->assertSame('', self::$kernel->handle(new Request('HEAD', '/'))->body);
    }

    public function testRedirects(): void
    {
        $slash = self::get('/contact/', ['a' => '1']);
        $this->assertSame([301, '/contact?a=1'], [$slash->status, $slash->headers['Location']]);
        $load = self::get('/old');
        $this->assertSame([302, '/new'], [$load->status, $load->headers['Location']]);
    }

    public function testNotFound(): void
    {
        foreach (['/nope', '/blog/gone', '/news/unlisted'] as $path) {
            $response = self::get($path);
            $this->assertSame(404, $response->status, $path);
            $this->assertStringContainsString('<h1>Lost</h1>', $response->body, $path);
        }
        $this->assertSame(200, self::get('/news/listed')->status);
        $this->assertSame(404, self::post('/news/unlisted')->status);
    }

    public function testNotFoundPageDoesNotInheritTheRequest(): void
    {
        $this->assertSame(404, self::get('/vanish')->status);
        $this->assertNull(\Mortise\Runtime\Context::$request);
        $seen = 'unset';
        $kernel = new Kernel(self::routerWithVanish(), ['main' => 'K_layout'], 'https://site.test', 'K_leak', log: function (\Throwable $e) use (&$seen) {
            $seen = $e->getMessage();
        });
        $this->assertSame(500, $kernel->handle(new Request('GET', '/vanish'))->status);
        $this->assertStringContainsString('request()', $seen);
    }

    private static function routerWithVanish(): Router
    {
        $router = new Router();
        $router->add('/vanish', 'K_vanish');

        return $router;
    }

    public function testOnlyDynamicAndPostRequestsSeeTheRequestAndAreNeverCached(): void
    {
        $search = self::get('/search', ['q' => '<x>']);
        $this->assertStringContainsString('<p>&lt;x&gt;</p>', $search->body);
        $this->assertSame('private, no-store', $search->headers['Cache-Control']);
        // A static page asking for the request fails, even right after a dynamic one.
        $this->assertSame(500, self::get('/leak')->status);
    }

    public function testFormSubmission(): void
    {
        $get = self::get('/contact');
        $this->assertStringContainsString('no errors|<input name="city" value="">', $get->body);

        $invalid = self::post('/contact', ['city' => '"Rio"', 'x' => ['a']]);
        $this->assertSame([422, 'private, no-store'], [$invalid->status, $invalid->headers['Cache-Control']]);
        $this->assertStringContainsString('Required|<input name="city" value="&quot;Rio&quot;">', $invalid->body);

        $sent = self::post('/contact', ['name' => 'Ann']);
        $this->assertSame([303, '/thanks'], [$sent->status, $sent->headers['Location']]);
    }

    public function testCrossSitePostIsRejected(): void
    {
        foreach ([[], ['origin' => 'https://evil.test'], ['sec-fetch-site' => 'cross-site'], ['origin' => 'null'],
            ['origin' => 'http://site.test'], ['origin' => 'https://site.test.evil.test'], ['sec-fetch-site' => 'same-site']] as $headers) {
            $this->assertSame(403, self::post('/contact', ['name' => 'a'], $headers)->status, json_encode($headers));
        }
        $this->assertSame(303, self::post('/contact', ['name' => 'a'], ['origin' => 'https://SITE.test'])->status);
    }

    public function testWrongMethods(): void
    {
        $this->assertSame([405, 'GET, HEAD'], [self::post('/')->status, self::post('/')->headers['Allow']]);
        $this->assertSame(405, self::$kernel->handle(new Request('PUT', '/contact'))->status);
    }

    public function testErrorsHideDetails(): void
    {
        foreach ([self::get('/boom'), self::post('/mute')] as $response) {
            $this->assertSame(500, $response->status);
            $this->assertStringNotContainsString('secret', $response->body);
            $this->assertSame('private, no-store', $response->headers['Cache-Control']);
        }
    }

    public function testRouteParametersTakeThePropType(): void
    {
        $this->assertStringContainsString('<p>6</p>', self::get('/item/5')->body);
        foreach (['abc', '05', '5_0', '99999999999999999999'] as $id) {
            $this->assertSame(404, self::get("/item/$id")->status, $id);
        }
        $this->assertSame(404, self::get('/blog/abc%0A')->status);
    }

    public function testRedirectSurvivesACatchOfExceptions(): void
    {
        $this->assertSame(303, self::post('/careful')->status);
    }

    public function testPostToTheSlashFormKeepsTheForm(): void
    {
        $this->assertSame(308, self::post('/contact/')->status);
    }

    public function testNotFoundFromAPrivatePageIsNeverCached(): void
    {
        $this->assertSame('private, no-store', self::get('/account')->headers['Cache-Control']);
    }

    public function testWarningsAndStrayOutputNeverReachTheVisitorInProduction(): void
    {
        ob_start();
        $response = self::get('/sloppy');
        $this->assertSame('', ob_get_clean());
        $this->assertSame([200, '<html><head></head><body><p>ok</p></body></html>'], [$response->status, $response->body]);
    }

    public function testDebugTurnsWarningsIntoErrors(): void
    {
        $router = new Router();
        $router->add('/sloppy', 'K_sloppy');
        $kernel = new Kernel($router, ['main' => 'K_layout'], 'https://site.test', debug: true, log: fn () => null);
        $response = $kernel->handle(new Request('GET', '/sloppy'));
        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('missing', $response->body);
    }

    public function testDebugOnlyNotesADeprecation(): void
    {
        $router = new Router();
        $router->add('/dated', 'K_dated');
        // What reaches $log fails "build" and "check", so a deprecation must not.
        $seen = [];
        $kernel = new Kernel($router, ['main' => 'K_layout'], 'https://site.test', debug: true, log: function (\Throwable $e) use (&$seen) {
            $seen[] = $e;
        });
        $file = tempnam(sys_get_temp_dir(), 'mortise');
        $before = ini_set('error_log', $file);
        try {
            $response = $kernel->handle(new Request('GET', '/dated'));
        } finally {
            ini_set('error_log', (string) $before);
        }
        $this->assertSame([200, []], [$response->status, $seen]);
        $this->assertStringContainsString('Deprecated: gone soon', file_get_contents($file));
        unlink($file);
    }

    public function testRedirectStaysOnTheSiteUnlessAskedTo(): void
    {
        foreach (['//evil.test', '/\\evil.test', 'https://evil.test', 'mailto:a@b.co', '', "/a\nb"] as $to) {
            $this->assertSame(500, self::get('/jump', ['to' => $to])->status, $to);
        }
        $this->assertSame('/a?b=1', self::get('/jump', ['to' => '/a?b=1'])->headers['Location']);
        $this->assertSame('https://e.com/', self::get('/jump', ['to' => 'https://e.com/', 'out' => '1'])->headers['Location']);
    }

    public function testArrayInputReadsAsEmptyText(): void
    {
        $request = new Request('POST', '/', ['q' => ['a']], ['name' => ['a'], 'city' => 'Rio']);
        $this->assertSame(['', '', 'Rio', ''], [$request->param('q'), $request->input('name'), $request->input('city'), $request->input('no')]);
    }

    public function testRequestFromPhpGlobals(): void
    {
        $request = Request::fromGlobals(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '//a/b?x=1', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'o'],
            ['x' => '1'],
            ['y' => '2']
        );
        $this->assertSame(
            ['POST', '//a/b', ['x' => '1'], ['y' => '2'], ['sec-fetch-site' => 'same-origin', 'origin' => 'o']],
            [$request->method, $request->path, $request->query, $request->post, $request->headers]
        );
    }
}
