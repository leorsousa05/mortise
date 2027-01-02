<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\DevServer;
use Mortise\Http\App;
use Mortise\Http\Request;

/** What a site's own PHP gets from the framework: its classes, the visitor's address, a status for refusals. */
final class SiteCodeTest extends SiteTestCase
{
    private const PAGE = <<<'MOR'
    <Server>
      function submit(Request $request)
      {
          invalid(['name' => \Shop\Greeting::text() . $request->ip()], (int) ($request->input('status') ?: 422));
      }

      function head(Head $head): void { $head->title('Form'); $head->description('A form.'); }
    </Server>
    <p>{\Shop\Greeting::text()}</p><p>{$errors['name'] ?? ''}</p>
    MOR;

    protected function setUp(): void
    {
        parent::setUp();
        $this->write([
            'src/app/Shop/Greeting.php' => '<?php namespace Shop; final class Greeting { public static function text(): string { return "hello "; } }',
            'src/pages/form.mor' => self::PAGE,
        ]);
    }

    private static function post(array $post = []): Request
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/form', 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_HOST' => '127.0.0.1:8000', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];

        return Request::fromGlobals($server, [], $post);
    }

    public function testAClassInAppIsFoundWithoutComposer(): void
    {
        $this->assertSame([], (new Builder($this->root))->check());
        $this->assertSame([], (new Builder($this->root))->build());
        $body = (new App("{$this->root}/dist/private"))->kernel()->handle(new Request('GET', '/form'))->body;
        $this->assertStringContainsString('<p>hello </p>', $body);
    }

    public function testALookupNeitherLoadsAFileTwiceNorLeavesApp(): void
    {
        $this->write([
            'src/app/Tools.php' => '<?php namespace Shop; final class Tools {}',
            'outside.php' => '<?php throw new \LogicException("loaded from outside app/");',
        ]);
        App::classes("{$this->root}/src/app");
        // The file declares another name than its own, so both lookups come to it.
        $this->assertFalse(class_exists('Tools'));
        $this->assertFalse(class_exists('Tools'));
        $this->assertTrue(class_exists('Shop\\Tools', false));
        spl_autoload_call('..\\outside');
    }

    public function testAPageSeesTheAddressAndChoosesTheStatusOfARefusal(): void
    {
        $dev = new DevServer($this->root, 'http://127.0.0.1:8000');
        $response = $dev->handle(self::post());
        $this->assertSame(422, $response->status);
        $this->assertStringContainsString('<p>hello 203.0.113.7</p>', $response->body);
        $this->assertSame(429, $dev->handle(self::post(['status' => '429']))->status);
        // A refusal is the visitor's fault: any other status is a mistake in the page.
        $this->assertSame(500, $dev->handle(self::post(['status' => '200']))->status);
    }
}
