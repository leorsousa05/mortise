<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\DevServer;
use Mortise\Http\App;
use Mortise\Http\Request;

/** client/*.js: written under its hash, found through an import map, and checked for. */
final class SharedFilesTest extends SiteTestCase
{
    private const ISLAND = "<i></i>\n<Client>\nimport { a } from 'client/shop/money.js';\nexport function mount() { a(); }\n</Client>\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->write([
            'src/client/shop/money.js' => "  export const a = () => 1;\n",
            'src/components/Price.mor' => self::ISLAND,
            'src/layouts/main.mor' => '<!doctype html><html lang="en"><head><script type="module" src="/own.js"></script></head><body><slot /></body></html>',
            'public/own.js' => '',
            'src/pages/index.mor' => self::HEAD . '<Price />',
            'src/pages/live.mor' => "<Server>dynamic; function head(Head \$head): void { \$head->title('L'); \$head->description('L'); }</Server>\n<Price />",
            'src/pages/plain.mor' => "<Server>function head(Head \$head): void { \$head->title('P'); \$head->description('P'); }</Server>\n<p>no island</p>",
        ]);
    }

    /** @return array<string, string> */
    private function map(string $html): array
    {
        $this->assertSame(1, preg_match_all('~<script type="importmap">(.*?)</script>~', $html, $m), $html);
        $this->assertLessThan(strpos($html, 'type="module"'), strpos($html, 'type="importmap"'));

        return json_decode($m[1][0], true)['imports'];
    }

    public function testTheBuildWritesSharedFilesAndMapsThemOnPagesWithIslands(): void
    {
        $this->assertSame([], (new Builder($this->root))->build());
        $public = "{$this->root}/dist/public";
        $static = $this->map(file_get_contents(glob("$public/_html/*/index.html")[0]));
        $this->assertSame(['client/shop/money.js'], array_keys($static));
        $url = $static['client/shop/money.js'];
        $this->assertMatchesRegularExpression('~^/_mortise/money-[0-9a-f]{10}\.js$~', $url);
        $this->assertSame("  export const a = () => 1;\n", file_get_contents($public . $url));
        $live = (new App("{$this->root}/dist/private"))->kernel()->handle(new Request('GET', '/live'))->body;
        $this->assertSame($static, $this->map($live));
        $plain = (new App("{$this->root}/dist/private"))->kernel()->handle(new Request('GET', '/plain'))->body;
        $this->assertStringNotContainsString('importmap', $plain . file_get_contents(glob("$public/_html/*/plain/index.html")[0]));
    }

    public function testNoMapWithoutSharedFiles(): void
    {
        unlink("{$this->root}/src/client/shop/money.js");
        $this->write(['src/components/Price.mor' => "<i></i>\n<Client>\nexport function mount() {}\n</Client>\n"]);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertStringNotContainsString('importmap', file_get_contents(glob("{$this->root}/dist/public/_html/*/index.html")[0]));
    }

    public function testDevServesASharedFileAndFollowsEdits(): void
    {
        $get = fn (string $path) => (new DevServer($this->root, 'http://127.0.0.1:8000'))
            ->handle(new Request('GET', $path, headers: ['host' => '127.0.0.1:8000']));
        $first = $this->map($get('/')->body)['client/shop/money.js'];
        $this->assertStringContainsString('javascript', $get($first)->headers['Content-Type']);
        $this->write(['src/client/shop/money.js' => "export const a = () => 2;\n"]);
        clearstatcache();
        $second = $this->map($get('/')->body)['client/shop/money.js'];
        $this->assertNotSame($first, $second);
        $this->assertStringContainsString('=> 2', $get($second)->body);
    }

    public function testHiddenAndOutsideFilesAreNotPublished(): void
    {
        $this->write(['src/client/.draft.js' => 'secret', 'outside.txt' => 'secret']);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertSame(['client/shop/money.js'], array_keys($this->map(file_get_contents(glob("{$this->root}/dist/public/_html/*/index.html")[0]))));
        symlink("{$this->root}/outside.txt", "{$this->root}/src/client/link.js");
        $found = array_map(fn ($d) => [$d->code, $d->file], (new Builder($this->root))->build());
        $this->assertSame([['E017', 'src/client/link.js']], $found);
    }

    public function testTheMapIsNotPutInsideAStyleOrTemplate(): void
    {
        $this->write(['src/layouts/main.mor' => '<!doctype html><html lang="en"><head><template><script></script></template></head><body><slot /></body></html>']);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertStringContainsString('<template><script></script></template>', file_get_contents(glob("{$this->root}/dist/public/_html/*/index.html")[0]));
    }

    public function testCheckReportsAnImportThatNamesNoFile(): void
    {
        $this->write([
            'src/components/Price.mor' => "<i></i>\n<Client>\nimport {\n  a,\n} from 'client/nope.js';\nimport \"client/two.js\";\nexport function mount() { import('client/three.js'); }\n</Client>\n",
            'src/client/x.js' => "// ok\nexport * from 'client/four.js';\nimport b from './shop/money.js';\n",
        ]);
        $found = array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->check());
        $this->assertSame([
            ['E028', 'src/components/Price.mor', 5], ['E028', 'src/components/Price.mor', 6], ['E028', 'src/components/Price.mor', 7],
            ['E028', 'src/client/x.js', 2], ['E028', 'src/client/x.js', 3],
        ], $found);
    }

    public function testImportsThatOnlyLookWrongAreNotReported(): void
    {
        $this->write([
            'src/client/x.js' => "// import a from 'client/no.js';\n/* from 'client/no.js' */\nconst s = \"import 'client/no.js'\";\nconst t = `\nfrom 'client/no.js'`;\nimport { a } from 'client/shop/money.js';\nimport z from '/own.js';\nimport y from '../own.js';\nexport const load = (n) => import('client/' + n + '.js');\n",
        ]);
        $this->assertSame([], (new Builder($this->root))->check());
    }
}
