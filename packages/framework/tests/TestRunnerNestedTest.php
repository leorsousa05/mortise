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
        $this->write(['components/Star.mor' => self::STAR, 'components/Row.mor' => self::ROW, 'components/Board.mor' => $board, 'tests/board.test' => $steps]);

        return (new TestRunner($this->root))->run();
    }

    public function testContextSaysWhatAComponentEmits(): void
    {
        $this->write(['components/Star.mor' => self::STAR, 'components/Row.mor' => self::ROW]);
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
        $this->write(['components/Star.mor' => self::STAR, 'components/Row.mor' => self::ROW, 'components/Board.mor' => str_replace('last = event', 'rows = addItem(rows, rows[0])', self::BOARD)]);
        $runner = new TestRunner($this->root);
        $problems = $runner->explore();

        $this->assertCount(1, $problems);
        $this->assertSame('components/Board.mor', $problems[0]->file);
        $this->assertStringContainsString('have the key', $problems[0]->message);
    }

    public function testAChildLoadsOnceHoweverOftenItIsUsed(): void
    {
        $log = str_replace('\\', '/', $this->root) . '/loads';
        $this->write([
            'components/Once.mor' => "<Server>\n  state int \$n = 0;\n  function load() { file_put_contents('$log', 'x', FILE_APPEND); }\n</Server>\n<Live>\n  state k = 0;\n</Live>\n<button on:click={k += 1}>{k}</button>\n",
            'components/Holder.mor' => "<Live>\n  state n = 0;\n</Live>\n<div><button on:click={n += 1}>More</button> <Once /></div>\n",
        ]);
        (new TestRunner($this->root))->explore();

        // Once for itself, once as a child.
        $this->assertSame('xx', file_get_contents($log));
    }
}
