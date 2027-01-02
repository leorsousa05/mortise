<?php
namespace Mortise\Tests;

use Mortise\Cli\TestRunner;
use Mortise\Runtime\Context;

final class SaveTest extends SiteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Context::$root = $this->root;
        Context::$storage = null;
    }

    private function lines_(string $name): array
    {
        return array_map(fn ($line) => json_decode($line, true), file("{$this->root}/storage/$name.jsonl", FILE_IGNORE_NEW_LINES));
    }

    public function testSaveAddsADatedLine(): void
    {
        \Mortise\save('orders', ['email' => 'a@b.pt', 'items' => ['tea']]);
        \Mortise\save('orders', ['email' => "c@d.pt\nx"]);
        [$first, $second] = $this->lines_('orders');
        $this->assertSame(['a@b.pt', ['tea']], [$first['email'], $first['items']]);
        $this->assertSame("c@d.pt\nx", $second['email']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $first['at']);
    }

    public function testSaveRefusesToDropAFieldNamedAt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \Mortise\save('o', ['at' => '18:00']);
    }

    public function testSaveRefusesANameThatIsAPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \Mortise\save('../outside', ['a' => 'b']);
    }

    public function testSaveSaysWhenItCannot(): void
    {
        $this->write(['storage' => 'a file, not a folder']);
        $this->expectException(\RuntimeException::class);
        \Mortise\save('orders', []);
    }

    public function testExportWritesCsvThatASpreadsheetDoesNotRun(): void
    {
        \Mortise\save('orders', ['name' => '=1+1', 'note' => 'say "hi", then go']);
        \Mortise\save('orders', ['name' => 'Ana', 'phone' => '+351 9', 'items' => ['tea', 'cake']]);
        [$code, $out] = $this->command('export', 'orders');
        $this->assertSame(0, $code);
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($out)));
        $this->assertSame(['at', 'name', 'note', 'phone', 'items'], $rows[0]);
        $this->assertSame(["'=1+1", 'say "hi", then go', '', ''], array_slice($rows[1], 1));
        $this->assertSame(['Ana', '', "'+351 9", '["tea","cake"]'], array_slice($rows[2], 1));

        // A file fetched from the host works too.
        $this->assertSame($out, $this->command('export', "{$this->root}/storage/orders.jsonl")[1]);
        [$code, , $errors] = $this->command('export', 'nothing');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('storage/nothing.jsonl', $errors);
    }

    public function testExportGuardsAFormulaAfterASeparatorToo(): void
    {
        \Mortise\save('o', ['a' => 'x;=1+1', 'b' => "y\n@cmd", 'c' => 'z "-2', 'd' => 'a-b=c']);
        $row = str_getcsv(explode("\n", trim($this->command('export', 'o')[1]), 2)[1], ',', '"', '');
        $this->assertSame(["x;'=1+1", "y\n'@cmd", "z \"'-2", 'a-b=c'], array_slice($row, 1));
    }

    public function testALineCutShortDoesNotTakeTheNextOne(): void
    {
        $this->write(['storage/o.jsonl' => '{"a":"cut']);
        \Mortise\save('o', ['a' => 'next']);
        $this->assertSame(['next'], array_column($this->lines_('o'), 'a'));
    }

    public function testBuildingAgainKeepsWhatVisitorsSent(): void
    {
        $this->command('build');
        $this->write(['dist/private/storage/m.jsonl' => "{}\n"]);
        $this->assertSame(0, $this->command('build')[0]);
        $this->assertFileExists("{$this->root}/dist/private/storage/m.jsonl");
        $this->assertSame([], glob("{$this->root}/dist.old-*"));

        // A static site has nowhere private: the old folder is kept instead.
        $this->assertSame(0, $this->command('build', '--static')[0]);
        $this->assertFileDoesNotExist("{$this->root}/dist/private/storage/m.jsonl");
        $this->assertCount(1, glob("{$this->root}/dist.old-*/private/storage/m.jsonl"));
    }

    public function testTestsNeverSeeTheRealStorage(): void
    {
        $this->write([
            'storage/n.txt' => 'real',
            'src/components/Seen.mor' => <<<'MOR'
<Server>
  state string $seen = '';
  function load(): void
  {
      $this->seen = is_file(\Mortise\root('/storage/n.txt')) ? 'real' : 'none';
  }
</Server>
<Live>
  fromServer seen: text;
</Live>
<p>{seen}</p>
MOR,
            'tests/a.test' => "test \"component\"\n render <Seen />\n expect text \"none\"\n",
        ]);
        $this->assertSame([], (new TestRunner($this->root))->run());
    }

    public function testATestCanExpectWhatWasSaved(): void
    {
        $this->write([
            'src/pages/index.mor' => "<Server>function submit(\\Mortise\\Http\\Request \$request) { \\Mortise\\save('orders', ['email' => \$request->input('email')]); redirect('/'); } function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }</Server>\n<form method=\"post\"><input name=\"email\" aria-label=\"Email\"><button>Send</button></form>",
            'tests/a.test' => "test \"saved\"\n visit \"/\"\n type \"a@b.pt\" into \"Email\"\n click \"Send\"\n expect saved \"orders\" with \"a@b.pt\"\n\ntest \"not saved\"\n visit \"/\"\n expect saved \"orders\" with \"a@b.pt\"\n",
        ]);
        $failures = (new TestRunner($this->root))->run();
        $this->assertCount(1, $failures);
        $this->assertSame(9, $failures[0]->line);
        $this->assertStringContainsString('Nothing was saved', $failures[0]->message);
    }
}
