<?php
namespace Mortise\Tests;

use Mortise\Build\DevServer;
use Mortise\Http\Request;
use Mortise\Http\Response;

final class SpamTest extends SiteTestCase
{
    private function site(string $config = ''): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test'$config];",
            'src/pages/index.mor' => "<Server>function submit(\\Mortise\\Http\\Request \$request) { \\Mortise\\save('m', \$request->post); redirect('/thanks'); } function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }</Server>\n"
                . "<!-- <form method=\"post\"> --><form method=\"POST\" class=\"a>b\"><input name=\"x\"></form><form action=\"https://other.test/f\" method=\"post\"></form><form><input name=\"q\"></form>",
        ]);
    }

    private function send(array $post, string $ip = '203.0.113.7'): Response
    {
        $headers = ['host' => '127.0.0.1:8000', 'origin' => 'http://127.0.0.1:8000'];

        return (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle(new Request($post === [] ? 'GET' : 'POST', '/', [], $post, $headers, $ip));
    }

    private function saved(): array
    {
        return is_file($file = "{$this->root}/storage/m.jsonl") ? file($file) : [];
    }

    public function testPostFormsOfTheSiteGetATrapField(): void
    {
        $this->site();
        $html = $this->send([])->body;
        $this->assertSame(1, substr_count($html, 'name="mortise_extra"'));
        $this->assertStringContainsString('<form method="POST" class="a&gt;b"><input type="text" name="mortise_extra" tabindex="-1" autocomplete="off" aria-hidden="true"', $html);
    }

    public function testAFilledTrapLooksLikeSuccessAndRunsNothing(): void
    {
        $this->site();
        $response = $this->send(['x' => '1', 'mortise_extra' => 'http://spam']);
        $this->assertSame([303, '/'], [$response->status, $response->headers['Location']]);
        $this->assertSame([], $this->saved());
    }

    public function testTheEmptyTrapIsNotAFieldOfTheSite(): void
    {
        $this->site();
        $this->assertSame('/thanks', $this->send(['x' => '1', 'mortise_extra' => ''])->headers['Location']);
        $this->assertStringNotContainsString('mortise_extra', $this->saved()[0]);
    }

    public function testOneAddressMayPostOnlySoOften(): void
    {
        $this->site(", 'spam' => 3");
        foreach ([303, 303, 303, 429, 429] as $status) {
            $this->assertSame($status, $this->send(['x' => '1'])->status);
        }
        $this->assertSame(303, $this->send(['x' => '1'], '203.0.113.8')->status);
        $this->assertCount(4, $this->saved());
        $this->assertStringNotContainsString('203.0.113', file_get_contents("{$this->root}/storage/posts.json"));
    }

    public function testTheDefaultLimitIsTwenty(): void
    {
        $this->site();
        for ($i = 0; $i < 20; $i++) {
            $this->send(['x' => '1']);
        }
        $this->assertSame(429, $this->send(['x' => '1'])->status);
    }

    public function testAnIpv6NetworkCountsAsOneVisitor(): void
    {
        $this->site(", 'spam' => 1");
        $this->assertSame(303, $this->send(['x' => '1'], '2001:db8:0:1::1')->status);
        $this->assertSame(429, $this->send(['x' => '1'], '2001:db8:0:1:ffff::2')->status);
        $this->assertSame(303, $this->send(['x' => '1'], '2001:db8:0:2::1')->status);
    }

    public function testIpv4AddressesWrittenAsIpv6StayApart(): void
    {
        $this->site(", 'spam' => 1");
        $this->assertSame(303, $this->send(['x' => '1'], '::ffff:203.0.113.1')->status);
        $this->assertSame(303, $this->send(['x' => '1'], '::ffff:203.0.113.2')->status);
        $this->assertSame(429, $this->send(['x' => '1'], '::ffff:203.0.113.1')->status);
    }

    public function testItCanBeTurnedOff(): void
    {
        $this->site(", 'spam' => false");
        $this->assertStringNotContainsString('mortise_extra', $this->send([])->body);
        $this->assertSame('/thanks', $this->send(['x' => '1', 'mortise_extra' => 'kept'])->headers['Location']);
    }

    public function testAWrongSettingIsReported(): void
    {
        $this->site(", 'spam' => 'lots'");
        $this->assertStringContainsString('spam', $this->send([])->body);
    }
}
