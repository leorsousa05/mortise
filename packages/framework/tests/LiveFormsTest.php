<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Cli\TestRunner;
use PHPUnit\Framework\Attributes\DataProvider;

/** Options from a list, checkboxes that fill a list, actions without brackets, and errors said once. */
final class LiveFormsTest extends SiteTestCase
{
    private function tests(string $component, string $steps): array
    {
        $this->write(['src/components/Form.mor' => $component, 'tests/f.test' => $steps]);

        return (new TestRunner($this->root))->run();
    }

    public function testAnActionNeedsNoBrackets(): void
    {
        $component = "<Live>\n  state open = false;\n  action toggle = open = !open;\n</Live>\n<div><button on:click={toggle()}>More</button><p>{open ? 'shown' : 'hidden'}</p></div>\n";

        $this->assertSame([], $this->tests($component, "test \"x\"\n  render <Form />\n  click \"More\"\n  expect text \"shown\"\n"));
    }

    public function testABoundSelectTakesItsOptionsFromAList(): void
    {
        $component = "<Server>\n  prop array \$bikes = [];\n</Server>\n<Live>\n  fromServer bikes: [{id: number, name: text}];\n  state bike = 2;\n</Live>\n"
            . "<div><label>Bike <select bind:value={bike}>{#each bikes as b (b.id)}<option value={b.id}>{b.name}</option>{/each}</select></label><p>chose {bike}</p></div>\n";

        $this->assertSame([], $this->tests($component, "test \"x\"\n  render <Form bikes={[{id: 1, name: 'Road'}, {id: 2, name: 'City'}]} />\n  expect text \"chose 2\"\n  type \"1\" into \"Bike\"\n  expect text \"chose 1\"\n"));
        $this->write(['src/pages/index.mor' => "<Server>\n  function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>\n<h1>T</h1>\n<Form bikes={[['id' => 1, 'name' => 'Road'], ['id' => 2, 'name' => 'City']]} client=\"load\" />"]);
        $this->assertSame([], array_values(array_filter((new Builder($this->root))->build(), fn ($p) => $p->code[0] === 'E')));
        $this->assertStringContainsString('value="2" selected', preg_replace('/ data-[\w-]+(="[^"]*")?/', '', file_get_contents(glob("{$this->root}/dist/public/_html/*/index.html")[0])));
    }

    public function testCheckboxesFillAList(): void
    {
        $component = "<Live>\n  state picked: [text] = ['bell'];\n  state ids: [number] = [];\n</Live>\n<div>\n"
            . "<label><input type=\"checkbox\" value=\"bell\" bind:group={picked}> Bell</label>\n"
            . "<label><input type=\"checkbox\" value=\"lamp\" bind:group={picked}> Lamp</label>\n"
            . "<label><input type=\"checkbox\" value=\"3\" bind:group={ids}> Three</label>\n"
            . "<p>has {join(picked, ' ')} and {sum(ids, i => i)}</p>\n</div>\n";

        $this->assertSame([], $this->tests($component, "test \"x\"\n  render <Form />\n  expect text \"has bell and 0\"\n  click \"Lamp\"\n  click \"Three\"\n  expect text \"has bell lamp and 3\"\n  click \"Bell\"\n  expect text \"has lamp and 3\"\n"));
    }

    public static function mistakes(): array
    {
        $live = static fn (string $declared, string $markup) => "<Live>\n  $declared\n</Live>\n<div>$markup</div>\n";

        return [
            'options that change' => [$live("state all = ['a']; state one = 'a';", '<select bind:value={one}>{#each all as a (a)}<option value={a}>{a}</option>{/each}</select>'), "cannot follow 'all'"],
            'a value that changes' => [$live("state one = 'a'; state other = 'b';", '<select bind:value={one}><option value={other}>x</option></select>'), "cannot follow 'other'"],
            'options from a row that changes' => [$live("state rows = [{id: 1, sizes: ['m']}]; state one = 'm';", '<ul>{#each rows as r (r.id)}<li><select bind:value={one}>{#each r.sizes as s (s)}<option value={s}>x</option>{/each}</select></li>{/each}</ul>'), 'cannot follow'],
            'a value from a row that changes' => [$live("state rows = [{id: 1, code: 'm'}]; state one = 'm';", '<ul>{#each rows as r (r.id)}<li><select bind:value={one}><option value={r.code}>x</option></select></li>{/each}</ul>'), 'cannot follow'],
            'true or false as a value' => [$live("state one = 'a'; state other = false;", '<select bind:value={one}><option value={true}>x</option></select>'), 'needs a text or a number'],
            'a number too large' => [$live('state all: [number] = [];', '<input type="checkbox" value="1e999" bind:group={all}>'), 'holds numbers'],
            'not a checkbox' => [$live('state all: [text] = [];', '<input value="a" bind:group={all}>'), 'type="checkbox"'],
            'not a list' => [$live("state one = 'a';", '<input type="checkbox" value="a" bind:group={one}>'), 'a list of texts or numbers'],
            'no value' => [$live('state all: [text] = [];', '<input type="checkbox" bind:group={all}>'), 'value='],
            'text into numbers' => [$live('state all: [number] = [];', '<input type="checkbox" value="a" bind:group={all}>'), 'holds numbers'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $component, string $message): void
    {
        $this->write(['src/components/Form.mor' => $component, 'src/pages/index.mor' => '<Form client="load" />']);
        $said = (new Builder($this->root))->check();

        $this->assertStringContainsString($message, implode("\n", array_column($said, 'message')));
    }

    public function testAFieldOfAFixedListIsNoChangeToOtherRows(): void
    {
        $this->write([
            'src/components/Form.mor' => "<Server>\n  prop array \$bikes = [];\n</Server>\n<Live>\n  fromServer bikes: [{name: text}];\n  state one = 'a';\n  state me = {name: 'x'};\n  action rename = me.name = 'y';\n</Live>\n"
                . "<div><select bind:value={one}>{#each bikes as b (b.name)}<option value={b.name}>{b.name}</option>{/each}</select><button on:click={rename()}>{me.name}</button></div>\n",
            'src/pages/index.mor' => '<Form bikes={[]} client="load" />',
        ]);

        $this->assertStringNotContainsString('printed once', implode("\n", array_column((new Builder($this->root))->check(), 'message')));
    }

    public function testAnErrorInAComponentIsSaidOnceAndPointsAtTheGuide(): void
    {
        $said = $this->tests("<Live>\n  state = 1;\n</Live>\n<div></div>\n", "test \"one\"\n  render <Form />\ntest \"two\"\n  render <Form />\n");

        $this->assertCount(1, $said);
        $this->assertStringContainsString('mortise guide live', $said[0]->fix);
    }
}
