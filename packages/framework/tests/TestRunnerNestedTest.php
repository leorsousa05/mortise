<?php
namespace Mortise\Tests;

use Mortise\Cli\TestRunner;

/** "mortise test" and the random testing of "check" with live components inside live components. */
final class TestRunnerNestedTest extends SiteTestCase
{
    private const STAR = <<<'MOR'
    <Server>
      prop string $who;
    </Server>

    <Live>
      fromServer who: text;
    </Live>

    <i><button on:click={emit('star', who)} aria-label={'Star ' + who}>*</button></i>
    MOR;

    private const ROW = <<<'MOR'
    <Server>
      prop array $item;
    </Server>

    <Live>
      fromServer item: {id: number, name: text};
      state n = 0;
    </Live>

    <li><button on:click={n += 1; emit('picked', item.name)} aria-label={'Add ' + item.name}>+</button> <span>{item.name} {n}</span> <Star who={item.name} on:star={emit('picked', 'star ' + event)} /></li>
    MOR;

    private const BOARD = <<<'MOR'
    <Live>
      state rows = [{id: 1, name: 'Pen'}, {id: 2, name: 'Paper'}];
      state last = '';
    </Live>

    <div>
      <p>Last: {last}</p>
      <button on:click={rows = sort(rows, r => 0 - r.id)}>Reverse</button>
      <button on:click={rows = filter(rows, r => r.id != 1)}>Drop</button>
      <ul>{#each rows as r (r.id)}<Row item={r} on:picked={last = event} />{/each}</ul>
    </div>
    MOR;

    private function board(string $steps, string $board = self::BOARD): array
    {
        $this->write(['src/components/Star.mor' => self::STAR, 'src/components/Row.mor' => self::ROW, 'src/components/Board.mor' => $board, 'tests/board.test' => $steps]);

        return (new TestRunner($this->root))->run();
    }

    public function testWhatPhpPrintsOnceIsTestedAroundButNotRun(): void
    {
        $this->write([
            'src/components/Tag.mor' => "<Server>\n  prop string \$text;\n  function load(): void { file_put_contents(dirname(__DIR__) . '/x', ''); }\n</Server>\n<b>{\$text}</b>\n",
            'src/components/Box.mor' => "<Live>\n  state n = 0;\n</Live>\n<div><Image src=\"/a.jpg\" alt=\"A\" /><Tag text=\"kept\" /><button on:click={n += 1}>Add</button><p>{n} added</p></div>\n",
            'tests/box.test' => "test \"around\"\n  render <Box />\n  click \"Add\"\n  expect text \"1 added\"\n  expect text \"kept\"\n",
        ]);

        $this->assertSame([], (new TestRunner($this->root))->run());
    }

    public function testMarksInsideWhatPhpPrintedBelongToOthers(): void
    {
        $this->write([
            'src/components/Inner.mor' => "<Live>\n  state n = 0;\n</Live>\n<div><button on:click={n += 1}>inner</button> <p>inner {n}</p></div>\n",
            'src/components/Wrap.mor' => "<div>{@html '<svg><path d=\"M0\"/></svg>'}<Inner client=\"load\" /></div>\n",
            'src/components/Box.mor' => "<Server>\n  prop array \$rows = [1];\n</Server>\n<Live>\n  fromServer rows: [number];\n  state hits = 0;\n</Live>\n<div><button on:click={hits += 1}>outer</button><ul>{#each rows as r (r)}<li><Wrap /></li>{/each}</ul><p>hits {hits}</p></div>\n",
            'tests/box.test' => "test \"own buttons\"\n  render <Box />\n  click \"outer\"\n  expect text \"hits 1\"\n",
        ]);

        $this->assertSame([], (new TestRunner($this->root))->run());

        $this->write(['tests/box.test' => "test \"theirs\"\n  render <Box />\n  click \"inner\"\n  expect text \"hits 0\"\n"]);
        [$problem] = (new TestRunner($this->root))->run() + [null];
        $this->assertStringNotContainsString('hits 1', (string) $problem?->message);
    }

    public function testContextSaysWhatAComponentEmits(): void
    {
        $this->write(['src/components/Star.mor' => self::STAR, 'src/components/Row.mor' => self::ROW]);
        $components = array_column((new \Mortise\Cli\Project($this->root))->context()['components'], null, 'name');

        $this->assertSame(['picked'], $components['Row']['live']['emits']);
        $this->assertSame(['star'], $components['Star']['live']['emits']);
    }

    public function testEachChildKeepsItsStateAndTellsItsParent(): void
    {
        $this->assertSame([], $this->board(
            "test \"board\"\n  render <Board />\n  click \"Add Paper\"\n  click \"Add Paper\"\n  expect text \"Paper 2\"\n  expect text \"Pen 0\"\n  expect text \"Last: Paper\"\n"
            . "  click \"Reverse\"\n  expect text \"Paper 2\"\n  click \"Drop\"\n  expect text \"Paper 2\"\n  expect no text \"Pen 0\"\n  click \"Star Paper\"\n  expect text \"Last: star Paper\"\n"
        ));
    }

    public function testRandomUseFindsWhatAChildBreaks(): void
    {
        $this->write(['src/components/Star.mor' => self::STAR, 'src/components/Row.mor' => self::ROW, 'src/components/Board.mor' => str_replace('last = event', 'rows = addItem(rows, rows[0])', self::BOARD)]);
        $runner = new TestRunner($this->root);
        $problems = $runner->explore();

        $this->assertCount(1, $problems);
        $this->assertSame('src/components/Board.mor', $problems[0]->file);
        $this->assertStringContainsString('have the key', $problems[0]->message);
    }

    public function testAChildLoadsOnceHoweverOftenItIsUsed(): void
    {
        $log = str_replace('\\', '/', $this->root) . '/loads';
        $this->write([
            'src/components/Once.mor' => "<Server>\n  state int \$n = 0;\n  function load() { file_put_contents('$log', 'x', FILE_APPEND); }\n</Server>\n<Live>\n  state k = 0;\n</Live>\n<button on:click={k += 1}>{k}</button>\n",
            'src/components/Holder.mor' => "<Live>\n  state n = 0;\n</Live>\n<div><button on:click={n += 1}>More</button> <Once /></div>\n",
        ]);
        (new TestRunner($this->root))->explore();

        // Once for itself, once as a child.
        $this->assertSame('xx', file_get_contents($log));
    }
}
