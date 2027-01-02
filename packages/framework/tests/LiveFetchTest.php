<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Cli\Project;
use Mortise\Cli\TestRunner;
use PHPUnit\Framework\Attributes\DataProvider;

/** fetch in live components: what the first view shows, what "mortise test" answers, what is refused. */
final class LiveFetchTest extends SiteTestCase
{
    private const PAGE = "<Server>\n  function head(Head \$head): void { \$head->title('Home'); \$head->description('Prices of the day.'); }\n</Server>\n";
    private const FETCH = "fetch prices: [{id: number, price: number}] from '/prices.json';";
    private const PRICES = <<<'MOR'
    <Live>
      fetch prices: [{id: number, price: number}] from '/prices.json';
      computed total = sum(prices, p => p.price);
    </Live>
    <div>
      <p hidden={!prices.loading}>Loading</p>
      {#if prices.error}<p>Could not load <button on:click={retry(prices)}>Try again</button></p>{/if}
      <ul>{#each prices as p (p.id)}<li>{formatMoney(p.price, 'EUR')}</li>{/each}</ul>
      <b>sum {total}</b>
    </div>
    MOR;

    private function tests(string $steps, string $component = self::PRICES): array
    {
        $this->write(['src/components/Prices.mor' => $component, 'tests/p.test' => $steps]);

        return (new TestRunner($this->root))->run();
    }

    public function testLoadingFailureRetryAndReply(): void
    {
        $this->assertSame([], $this->tests(
            "test \"arrive\"\n  render <Prices />\n  expect text \"Loading\"\n  expect text \"sum 0\"\n  reply \"/prices.json\" with error\n  expect text \"Could not load\"\n"
            . "  click \"Try again\"\n  expect no text \"Could not load\"\n  reply \"/prices.json\" with [{id: 1, price: 2, extra: 1}]\n  expect text \"€2.00\"\n  expect text \"sum 2\"\n",
        ));
    }

    public function testAnAddressThatFollowsState(): void
    {
        $component = "<Live>\n  state id = 1;\n  fetch stock: {left: number} from id == 0 ? null : '/stock/' + id + '.json';\n</Live>\n"
            . "<div><button on:click={id += 1}>Next</button><button on:click={id = 0}>None</button><p>{stock.loading ? 'wait' : 'left ' + (stock.left ?? 'nothing')}</p></div>\n";
        $this->assertSame([], $this->tests(
            "test \"changes\"\n  render <Prices />\n  reply \"/stock/1.json\" with {left: 3}\n  expect text \"left 3\"\n  click \"Next\"\n  expect text \"wait\"\n  reply \"/stock/2.json\" with {left: 5}\n  expect text \"left 5\"\n  click \"None\"\n  expect text \"left nothing\"\n",
            $component,
        ));
    }

    public function testAReplyNobodyWaitsForOrOfAnotherShapeFails(): void
    {
        [$problem] = $this->tests("test \"x\"\n  render <Prices />\n  reply \"/other.json\" with []\n");
        $this->assertStringContainsString('Waiting: "/prices.json"', $problem->message);
        [$problem] = $this->tests("test \"x\"\n  render <Prices />\n  reply \"/prices.json\" with [{id: 1}]\n");
        $this->assertStringContainsString('prices[0].price', $problem->message);
    }

    public function testReadsARowByItsPlaceAndALambdaMayShareTheName(): void
    {
        $component = "<Live>\n  " . self::FETCH . "\n  state cart = [{qty: 1}];\n  computed n = sum(cart, prices => prices.qty);\n</Live>\n<div><b>{prices[0].price} of {n}</b></div>\n";

        $this->assertSame([], $this->tests("test \"x\"\n  render <Prices />\n  reply \"/prices.json\" with [{id: 1, price: 7}]\n  expect text \"7 of 1\"\n", $component));
    }

    public static function pending(): array
    {
        return [
            'the name' => ['', '{found}'],
            'a field' => ['', '{found.items}'],
            'a computed value' => ['computed all = found.items;', '{all}'],
            'one side of a choice' => ['state on = true;', '{on ? found.items : []}'],
            'a fallback' => ['state none: [number] = [];', '{none ?? found.items}'],
        ];
    }

    #[DataProvider('pending')]
    public function testFetchedDataNeedsAValueBeforeAChildTakesIt(string $declared, string $passed): void
    {
        $this->write([
            'src/components/Kid.mor' => "<Server>\n  prop array \$rows = [];\n</Server>\n<Live>\n  fromServer rows: [number];\n</Live>\n<div>{length(rows)}</div>\n",
            'src/components/Prices.mor' => "<Live>\n  fetch found: {items: [number]} from '/found.json';\n  $declared\n</Live>\n<div><Kid rows=$passed /></div>\n",
            'src/pages/index.mor' => self::PAGE . '<Prices client="load" />',
            'public/found.json' => '{"items":[1]}',
        ]);

        $this->assertStringContainsString('until it arrives', implode("\n", array_column((new Builder($this->root))->check(), 'message')));
    }

    public function testTheCheckReadsTheFileAsABrowserWould(): void
    {
        $this->write([
            'src/components/Prices.mor' => "<Live>\n  fetch a: [number] from '/a%20b.json?v=2';\n</Live>\n<div>{length(a)}</div>\n",
            'src/pages/index.mor' => self::PAGE . '<Prices client="load" />',
            'public/a b.json' => "\xEF\xBB\xBF[1]",
        ]);

        $this->assertSame([], array_values(array_filter((new Builder($this->root))->check(), fn ($p) => $p->code[0] === 'E')));
    }

    public static function mistakes(): array
    {
        $live = static fn (string $declared, string $markup = '<p>x</p>') => "<Live>\n  $declared\n</Live>\n<div>$markup</div>\n";

        return [
            'no shape' => [$live("fetch prices from '/prices.json';"), 'Say what it holds'],
            'another site' => [$live("fetch a: [number] from 'https://x.test/a.json';"), 'files of this site'],
            'public in the address' => [$live("fetch a: [number] from '/public/prices.json';"), 'without /public'],
            'leaves public' => [$live("fetch a: [number] from '/../outside.json';"), 'cannot go up'],
            'retry of nothing' => [$live(self::FETCH, '<button on:click={retry()}>x</button>'), 'Write retry('],
            'reads computed' => [$live("computed n = 1; fetch a: [number] from '/a' + n + '.json';"), "cannot read 'n'"],
            'assigned' => [$live(self::FETCH, '<button on:click={prices = []}>x</button>'), 'is fetched'],
            'retry of another' => [$live(self::FETCH, '<button on:click={retry(x)}>x</button>'), 'Write retry('],
            'unknown part' => [$live(self::FETCH, '<p>{prices.isLoading}</p>'), 'prices.loading and prices.error'],
            'field called loading' => [$live("fetch a: {loading: bool} from '/prices.json';"), 'loading'],
            'printed once' => [$live(self::FETCH, '<Image src="/a.jpg" alt={prices.loading ? \'a\' : \'b\'} />'), "cannot follow 'prices'"],
            'no file' => [$live("fetch a: [number] from '/none.json';"), 'There is no public/none.json'],
            'file of another shape' => [$live("fetch a: [text] from '/prices.json';"), 'a[0]'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $component, string $message): void
    {
        $this->write(['src/components/Prices.mor' => $component, 'src/pages/index.mor' => self::PAGE . '<Prices client="load" />', 'public/prices.json' => '[{"id":1,"price":2}]']);
        $said = implode("\n", array_column((new Builder($this->root))->check(), 'message'));

        $this->assertStringContainsString($message, $said);
    }

    public function testAGoodSiteChecksBuildsAndContextNamesTheFetch(): void
    {
        $this->write(['src/components/Prices.mor' => self::PRICES, 'src/pages/index.mor' => self::PAGE . '<Prices client="load" />', 'public/prices.json' => '[{"id":1,"price":2}]']);

        $this->assertSame([], array_values(array_filter((new Builder($this->root))->check(), fn ($p) => $p->code[0] === 'E')));
        $this->assertSame([], array_values(array_filter((new Builder($this->root))->build(), fn ($p) => $p->code[0] === 'E')));
        $this->assertNotSame([], glob($this->root . '/dist/public/_mortise/fetch-*.js'));
        $this->assertFileExists($this->root . '/dist/public/prices.json');
        $components = array_column((new Project($this->root))->context()['components'], null, 'name');
        $this->assertSame('[{id: number, price: number}]', $components['Prices']['live']['fetch']->prices);
    }
}
