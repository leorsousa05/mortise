<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Cli\Project;
use Mortise\Cli\TestRunner;
use PHPUnit\Framework\Attributes\DataProvider;

/** "shared": one value for every live component on a page. */
final class LiveSharedTest extends SiteTestCase
{
    private const DECLARE = "shared cart: [{id: number, qty: number}] = [];\n";
    private const BUY = "<Live>\n  " . self::DECLARE . "  action add() = cart = addItem(cart, {id: length(cart) + 1, qty: 1});\n</Live>\n<div><button on:click={add()}>Buy</button></div>\n";
    private const BASKET = "<Live>\n  " . self::DECLARE . "  computed total = sum(cart, r => r.qty);\n</Live>\n"
        . "<div><p>{total} in the basket</p><ul>{#each cart as r (r.id)}<li><button on:click={r.qty += 1} aria-label={'More of ' + r.id}>+</button> {r.qty}</li>{/each}</ul></div>\n";

    private function tests(string $steps, array $more = []): array
    {
        $this->write(['src/components/Buy.mor' => self::BUY, 'src/components/Basket.mor' => self::BASKET, 'tests/cart.test' => $steps] + $more);

        return (new TestRunner($this->root))->run();
    }

    public function testComponentsRenderedTogetherSeeOneValue(): void
    {
        $this->assertSame([], $this->tests(
            "test \"cart\"\n  render <Buy />\n  render <Basket />\n  expect text \"0 in the basket\"\n  click \"Buy\"\n  click \"Buy\"\n  expect text \"2 in the basket\"\n  click \"More of 2\"\n  expect text \"3 in the basket\"\n"
            . "test \"starts empty again\"\n  render <Basket />\n  expect text \"0 in the basket\"\n"
        ));
    }

    public function testAChildAndAComponentInAListShareTheValue(): void
    {
        $this->assertSame([], $this->tests(
            "test \"nested\"\n  render <Shop />\n  click \"Buy\"\n  expect text \"1 in the basket\"\n  expect text \"1 chosen\"\n",
            ['src/components/Shop.mor' => "<Live>\n  " . self::DECLARE . "</Live>\n<div><p>{length(cart)} chosen</p><Buy /><Basket /></div>\n"],
        ));
    }

    public function testASavedValueIsSharedAndContextSaysSo(): void
    {
        $box = "<Live>\n  saved box: [number] = [];\n  action add() = box = addItem(box, 1);\n</Live>\n<div><button on:click={add()}>Put</button><p>{length(box)} kept</p></div>\n";
        $this->write([
            'src/components/Box.mor' => $box,
            'tests/box.test' => "test \"put\"\n  render <Box />\n  click \"Put\"\n  expect text \"1 kept\"\n",
        ]);

        $this->assertSame([], (new TestRunner($this->root))->run());
        [$component] = (new Project($this->root))->context()['components'];
        $this->assertSame('saved [number]', $component['live']['shared']->box);
    }

    public static function mistakes(): array
    {
        $one = static fn (string $block) => "<Live>\n  $block\n</Live>\n<div></div>\n";

        return [
            'no shape' => [$one('shared n = 0;'), 'shared n: [shape]'],
            'a name in the value' => [$one("state m = 1;\n  shared n: number = m;"), 'fixed value'],
            'wrong value' => [$one("shared n: number = 'a';"), 'holds a number, not text'],
            'read by a first value' => [$one("shared n: number = 0;\n  state m = n;"), 'is shared'],
            'a field no object may have' => [$one('shared n: {__proto__: text} = {__proto__: \'a\'};'), 'cannot be a field'],
            'saved in one file only' => [$one('saved cart: [{id: number, qty: number}] = [];'), 'src/components/Buy.mor'],
            'other shape' => [$one('shared cart: [number] = [];'), 'src/components/Buy.mor'],
            'other first value' => [$one('shared cart: [{id: number, qty: number}] = [{id: 1, qty: 1}];'), 'src/components/Buy.mor'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $component, string $message): void
    {
        $this->write(['src/components/Buy.mor' => self::BUY, 'src/components/Other.mor' => $component, 'src/pages/index.mor' => self::HEAD . '<Buy />']);
        $said = implode("\n", array_map(fn ($p) => "$p->file $p->message", (new Builder($this->root))->check()));

        $this->assertStringContainsString($message, $said);
    }

    public function testThePageShowsTheFirstValueAndContextNamesIt(): void
    {
        $this->write(['src/components/Basket.mor' => self::BASKET, 'src/pages/index.mor' => self::HEAD . '<Basket client="load" />']);
        $answer = (new Builder($this->root))->answer('/');

        $this->assertSame([], $answer['problems']);
        $this->assertStringContainsString('0<!--/m--> in the basket', $answer['body']);
        [$basket] = (new Project($this->root))->context()['components'];
        $this->assertSame('[{id: number, qty: number}]', $basket['live']['shared']->cart);
    }
}
