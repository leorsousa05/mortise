<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\DevServer;
use Mortise\Http\Request;

/** What is decided by where a file is: each of these stops working without a word if a folder name is wrong. */
final class LayoutTest extends SiteTestCase
{
    /** @return list<array{string, string}> code and file */
    private function problems(array $files): array
    {
        $this->write($files);

        return array_map(fn ($p) => [$p->code, $p->file], (new Builder($this->root))->check());
    }

    public function testALiveBlockInAPageOrLayoutIsRefused(): void
    {
        $live = "<Live>\n  state int n = 0;\n</Live>\n";
        $this->assertSame([['E033', 'src/pages/index.mor']], $this->problems(['src/pages/index.mor' => $live . '<p>{n}</p>']));
        $this->assertSame([['E033', 'src/layouts/main.mor']], $this->problems([
            'src/pages/index.mor' => self::HEAD,
            'src/layouts/main.mor' => $live . '<html lang="en"><head></head><body><slot /></body></html>',
        ]));
    }

    public function testBodyStyledInAComponentIsReported(): void
    {
        $this->assertSame([['E014', 'src/components/C.mor']], $this->problems([
            'src/components/C.mor' => "<i></i>\n<style>\nbody { margin: 0 }\n</style>\n",
        ]));
    }

    public function testThe404PageNeedsNoDescription(): void
    {
        $this->assertSame([], $this->problems(['src/pages/404.mor' => "<Server>function head(Head \$head): void { \$head->title('Lost'); }</Server>\n<p>lost</p>"]));
    }

    public function testAnImportWithSrcIsReported(): void
    {
        $this->assertSame([['E028', 'src/components/I.mor']], $this->problems([
            'src/client/a.js' => "export const a = 1;\n",
            'src/components/I.mor' => "<i></i>\n<Client>\nimport 'src/client/a.js';\nexport function mount() {}\n</Client>\n",
            'src/pages/index.mor' => self::HEAD . '<I />',
        ]));
    }

    public function testDevSeesEditsInLayoutsAndComponents(): void
    {
        $get = fn () => (new DevServer($this->root, 'http://127.0.0.1:8000'))
            ->handle(new Request('GET', '/', [], headers: ['host' => '127.0.0.1:8000']))->body;
        $layout = fn (string $word) => "<!doctype html><html lang=\"en\"><head></head><body><p>$word</p><slot /></body></html>";
        $this->write(['src/layouts/main.mor' => $layout('one'), 'src/components/C.mor' => '<i>first</i>', 'src/pages/index.mor' => self::HEAD . '<C />']);
        $this->assertStringContainsString('<p>one</p>', $get());
        $this->write(['src/layouts/main.mor' => $layout('two')]);
        clearstatcache();
        $this->assertStringContainsString('<p>two</p>', $get());
        $this->write(['src/components/C.mor' => '<i>second</i>']);
        clearstatcache();
        $this->assertStringContainsString('<i>second</i>', $get());
    }

    public function testOnlyAppConfigAndDataArePrivate(): void
    {
        $this->write(['src/app/A.php' => '<?php final class A {}', 'src/notes.txt' => 'x']);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertSame(['.', '..', 'app'], scandir("{$this->root}/dist/private/src"));
    }

    public function testTheOldLayoutIsNotRead(): void
    {
        $this->write(['pages/old.mor' => '<p>old</p>']);
        $this->assertSame(404, (new Builder($this->root))->answer('/old')['status']);
    }
}
