<?php
namespace Mortise\Tests;

use Mortise\Cli\Guide;
use Mortise\Cli\TestRunner;

final class TestRunnerTest extends SiteTestCase
{
    private const LIST = <<<'MOR'
    <Server>
      prop array $products = [];
    </Server>

    <Live>
      fromServer products: [{id: number, name: text}];
      state search = '';
      state added: [{id: number, name: text}] = [];
      computed found = products.filter(p => toLowerCase(p.name).includes(toLowerCase(search)));
      action add(p) = added = addItem(added, p);
    </Live>

    <div>
      <label>Search <input bind:value={search}></label>
      <p>{length(found)} found, {length(added)} added</p>
      <ul>{#each found as p (p.id)}<li><span>{p.name}</span> <button on:click={add(p)} aria-label={'Add ' + p.name}>+</button></li>{/each}</ul>
      <p hidden={length(added) == 0}>Thanks</p>
      <form on:submit.prevent={search = 'zzz'}><button>Go</button></form>
    </div>
    MOR;

    private function tests(string $steps): array
    {
        $this->write(['src/components/Shop.mor' => self::LIST, 'tests/shop.test' => $steps]);

        return (new TestRunner($this->root))->run();
    }

    private const RENDER = "test \"shop\"\n  render <Shop products={[{id: 1, name: 'Pen'}, {id: 2, name: 'Paper'}]} />\n";

    public function testAPassingFile(): void
    {
        $this->assertSame([], $this->tests(
            self::RENDER
            . "  expect text \"2 found, 0 added\"\n  expect no text \"Thanks\"\n"
            . "  type \"pap\" into \"Search\"\n  expect text \"1 found\"\n  expect no text \"Pen\"\n"
            . "  click \"Add Paper\"\n  expect text \"1 added\"\n  expect text \"Thanks\"\n"
            . "  click \"Go\"\n  expect text \"0 found\"\n"
        ));
    }

    public function testAFailureSaysWhereAndWhatIsThere(): void
    {
        [$problem] = $this->tests(self::RENDER . "  expect text \"3 found\"\n");

        $this->assertSame(['tests/shop.test', 3], [$problem->file, $problem->line]);
        $this->assertStringContainsString('2 found', $problem->message);
        $this->assertStringContainsString('mortise test tests/shop.test', $problem->fix);
    }

    public function testAnUnknownButtonListsWhatExists(): void
    {
        [$problem] = $this->tests(self::RENDER . "  click \"Buy\"\n");

        $this->assertStringContainsString('"Add Pen", "Add Paper", "Go"', $problem->message);
    }

    public function testASyntaxErrorNamesItsLine(): void
    {
        [$problem] = $this->tests(self::RENDER . "  press Go\n");

        $this->assertSame(3, $problem->line);
        $this->assertStringContainsString('click "…"', $problem->message);
    }

    public function testAMistakeInTheComponentIsReportedThere(): void
    {
        $this->write(['src/components/Bad.mor' => "<Live>\n  state n = 0;\n</Live>\n<p>{m}</p>\n", 'tests/bad.test' => "test \"a\"\n  render <Bad />\n"]);
        [$problem] = (new TestRunner($this->root))->run();

        $this->assertSame('src/components/Bad.mor', $problem->file);
    }

    private const ODD = <<<'MOR'
    <Server>
      prop array $cart = [];
    </Server>

    <Live>
      fromServer cart: [{id: number, qty: number}];
      state clicks = 0;
      state sent = 0;
      state open = false;
      state n = 0;
      state x = '';
      state size = 's';
      computed total = sum(cart, c => c.qty);
    </Live>

    <div>
      <form on:submit.prevent={sent += 1}><button on:click={clicks += 1}>Save</button><button on:click.prevent={clicks += 10}>Keep</button></form>
      <div on:click={open = !open}><button type="button" on:click={clicks += 100}>Like</button></div>
      <input aria-label="Name" on:input={n += 1} bind:value={x}>
      <input aria-label="Code" bind:value={x} disabled={true}>
      <label><span>Size</span> <select bind:value={size}><option value="s">Small</option><option value="l">Large</option></select></label>
      <ul>{#each cart as c (c.id)}<li><button type="button" on:click={c.qty += 1}>More</button></li>{/each}</ul>
      <p>clicks {clicks} sent {sent} open {open ? 'yes' : 'no'} typed {n} size {size} total {total}</p>
    </div>
    MOR;

    private function odd(string $steps): array
    {
        $this->write(['src/components/Odd.mor' => self::ODD, 'tests/odd.test' => "test \"a\"\n  render <Odd cart={[{id: 1, qty: 1}]} />\n$steps"]);

        return array_map(fn ($p) => $p->message, (new TestRunner($this->root))->run());
    }

    public function testEventsDoWhatABrowserDoes(): void
    {
        $this->assertSame([], $this->odd(
            "click \"Save\"\nexpect text \"clicks 1 sent 1\"\nclick \"Keep\"\nexpect text \"clicks 11 sent 1\"\n"
            . "click \"Like\"\nexpect text \"clicks 111 sent 1 open yes\"\n"
            . "type \"a\" into \"Name\"\nexpect text \"typed 1\"\ntype \"Large\" into \"Size\"\nexpect text \"size l\"\n"
            . "click \"More\"\nexpect text \"total 2\"\n"
        ));
    }

    public function testAVisitorCannotTypeWhatTheFieldRefuses(): void
    {
        $this->assertStringContainsString('disabled', $this->odd("type \"z\" into \"Code\"\n")[0]);
        $this->assertStringContainsString('"Small", "Large"', $this->odd("type \"Huge\" into \"Size\"\n")[0]);
    }

    private const ORDER = <<<'MOR'
    <Server>
      prop array $sent = [];
      prop array $wrong = [];
    </Server>

    <Live>
      fromServer sent: {name: text}, wrong: {name: text};
      state name = sent.name ?? '';
      state gift = false;
    </Live>

    <form method="post">
      <label>Name <input name="name" bind:value={name}></label>
      <p hidden={wrong.name == null}>{wrong.name}</p>
      <label><input type="checkbox" name="gift" bind:checked={gift}> Gift wrap</label>
      {#if gift}<p>Wrapped for free</p>{/if}
      <button disabled={trim(name) == ''}>Send order</button>
    </form>
    MOR;

    private function order(string $steps): array
    {
        $this->write(['src/components/Order.mor' => self::ORDER, 'tests/order.test' => "test \"a\"\n  render <Order wrong={{name: 'Too short'}} sent={{name: ''}} />\n$steps"]);

        return array_map(fn ($p) => $p->message, (new TestRunner($this->root))->run());
    }

    public function testAFormIsTickedFilledAndSent(): void
    {
        $this->assertSame([], $this->order(
            "expect text \"Too short\"\nexpect disabled \"Send order\"\nexpect no text \"Wrapped\"\n"
            . "click \"Gift wrap\"\nexpect text \"Wrapped for free\"\nclick \"Gift wrap\"\nexpect no text \"Wrapped\"\n"
            . "type \"Ann\" into \"Name\"\nexpect enabled \"Send order\"\nclick \"Send order\"\n"
        ));
    }

    public function testExpectingTheWrongStateOfAButtonFails(): void
    {
        $this->assertStringContainsString('disabled', $this->order("expect enabled \"Send order\"\n")[0]);
    }

    public function testRandomUseFindsABreakAndReplaysItInTheFewestSteps(): void
    {
        $this->write([
            'src/components/Rows.mor' => "<Server>\n  prop int \$first;\n</Server>\n<Live>\n  fromServer first: number;\n  state rows = [1];\n</Live>\n"
                . "<div><button on:click={rows = addItem(rows, 2)}>Add</button><button on:click={rows = rows}>Same</button><ul>{#each rows as r (r)}<li>{r + first}</li>{/each}</ul></div>\n",
            'src/components/Fine.mor' => "<Live>\n  state n = 0;\n  state q = '';\n</Live>\n<div><input aria-label=\"Q\" bind:value={q}><button on:click={n += 1}>Add</button> {n} {q}</div>\n",
        ]);
        $runner = new TestRunner($this->root);
        $problems = $runner->explore();

        $this->assertCount(1, $problems);
        $this->assertSame('src/components/Rows.mor', $problems[0]->file);
        $this->assertStringContainsString('key', $problems[0]->message);
        $this->assertSame(2, substr_count($problems[0]->fix, 'click "Add"'));
        $this->assertStringNotContainsString('click "Same"', $problems[0]->fix);

        // What it prints is a test that fails the same way.
        $this->write(['tests/replay.test' => substr($problems[0]->fix, strpos($problems[0]->fix, 'test "'))]);
        [$again] = $runner->run('tests/replay.test');
        $this->assertStringContainsString('key', $again->message);
    }

    public function testRandomUseRunsLoadOnce(): void
    {
        $this->write(['src/components/Stock.mor' => "<Server>\n  prop string \$id;\n  state int \$n = 0;\n  function load(): void { file_put_contents(" . var_export("{$this->root}/loads", true) . ", '.', FILE_APPEND); }\n</Server>\n"
            . "<Live>\n  fromServer n: number;\n  state c = 0;\n</Live>\n<div><button on:click={c += 1}>Add</button> {c + n}</div>\n"]);

        $this->assertSame([], (new TestRunner($this->root))->explore());
        $this->assertSame('.', file_get_contents("{$this->root}/loads"));
    }

    private function say(string $component, string $steps): array
    {
        $this->write(['src/components/Say.mor' => $component, 'tests/say.test' => "test \"a\"\n  render <Say />\n$steps"]);

        return array_map(fn ($p) => $p->message, (new TestRunner($this->root))->run());
    }

    public function testComputedValuesFollowBetweenTheHandlersOfOneElement(): void
    {
        $this->assertSame([], $this->say(
            "<Live>\n  state items = ['a', 'b'];\n  state q = '';\n  state c = 0;\n  computed found = filter(items, i => includes(i, q));\n</Live>\n<div><label>Q <input bind:value={q} on:input={c = length(found)}></label><p>count {c}</p></div>\n",
            "type \"a\" into \"Q\"\nexpect text \"count 1\"\n",
        ));
    }

    public function testRadiosAreClickedAndADisabledFieldsetDisables(): void
    {
        $component = "<Live>\n  state plan = 'free';\n</Live>\n<div><label><input type=\"radio\" name=\"p\" checked={plan == 'pro'} on:change={plan = 'pro'}> Pro</label>"
            . "<fieldset disabled={plan == 'free'}><button on:click={plan = 'free'}>Downgrade</button></fieldset></div>\n";

        $this->assertSame([], $this->say($component, "expect disabled \"Downgrade\"\nclick \"Pro\"\nexpect enabled \"Downgrade\"\n"));
        $this->assertStringContainsString('disabled', $this->say($component, "click \"Downgrade\"\n")[0]);
    }

    public function testMadeUpPropsThatTheServerCannotUseAreNotABreak(): void
    {
        $this->write(['src/components/Tabs.mor' => "<Server>\n  prop string \$start = 'all';\n  prop array \$titles = ['all' => 'Everything'];\n  state string \$heading = '';\n  function load(): void { \$this->heading = \$this->titles[\$this->start]; }\n</Server>\n"
            . "<Live>\n  fromServer start: text, heading: text;\n</Live>\n<div><p>{heading} {start}</p></div>\n"]);

        $this->assertSame([], (new TestRunner($this->root))->explore());
    }

    public function testTheGuidePrintsOneTopic(): void
    {
        $this->assertStringContainsString('<Live>', Guide::topic('live'));
        $this->assertContains('live', Guide::topics());
        $this->expectExceptionMessage('live');
        Guide::topic('nonsense');
    }
}
