<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\DevServer;
use Mortise\Cli\Project;
use Mortise\Cli\TestRunner;
use Mortise\Http\Request;
use Mortise\Runtime\Context;

/** Where a site's own PHP finds the project, whatever runs it. */
final class RootTest extends SiteTestCase
{
    private const PAGE = "<Server>\n  dynamic;\n  function head(Head \$head): void { \$head->title('W'); \$head->description('W'); }\n</Server>\n<p>{\\Mortise\\root('storage/x')}</p>";

    private ?string $before = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = Context::$root;
        $this->write(['src/pages/where.mor' => self::PAGE]);
    }

    protected function tearDown(): void
    {
        Context::$root = $this->before;
        parent::tearDown();
    }

    public function testDevAndRenderGiveTheProjectNotTheCache(): void
    {
        $expected = "<p>{$this->root}/storage/x</p>";
        // Twice: the second answer comes from the cached compile.
        foreach ([1, 2] as $again) {
            $response = (new DevServer($this->root, 'http://127.0.0.1:8000'))
                ->handle(new Request('GET', '/where', [], headers: ['host' => '127.0.0.1:8000']));
            $this->assertStringContainsString($expected, $response->body);
        }
        $this->assertStringContainsString($expected, (new Builder($this->root))->answer('/where')['body']);
    }

    public function testTheBuiltSiteGivesItsPrivateFolder(): void
    {
        $this->assertSame([], (new Builder($this->root))->build());
        $this->write(['serve.php' => "<?php \$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['REQUEST_URI'] = '/where'; require __DIR__ . '/dist/public/index.php';"]);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$this->root}/serve.php"), $out);
        $this->assertStringContainsString('/private/storage/x</p>', implode("\n", $out));
    }

    public function testEveryEntrySetsIt(): void
    {
        foreach ([Builder::class, TestRunner::class, Project::class] as $class) {
            Context::$root = null;
            new $class($this->root);
            $this->assertSame($this->root, \Mortise\root(), $class);
        }
    }

    public function testWithoutAProjectItThrows(): void
    {
        Context::$root = null;
        $this->expectException(\LogicException::class);
        \Mortise\root();
    }
}
