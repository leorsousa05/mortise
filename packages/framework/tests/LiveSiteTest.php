<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Cli\Project;

final class LiveSiteTest extends SiteTestCase
{
    private const COUNTER = "<Live>\n  state total = 2.5;\n</Live>\n\n<p><button on:click={total += 1}>Add</button> {formatMoney(total, 'EUR')} <a href={'/x'}>x</a></p>\n";

    private function scripts(): array
    {
        return array_map(fn ($file) => preg_replace('/-[0-9a-f]{10}\.js$/', '', basename($file)), glob("{$this->root}/dist/public/_mortise/*.js"));
    }

    public function testContextSaysWhatALiveComponentReads(): void
    {
        $this->write(['src/components/Shop.mor' => "<Server>\n  prop array \$items;\n</Server>\n<Live>\n  fromServer items: [{id: number}];\n</Live>\n<p></p>\n"]);
        [$shop] = (new Project($this->root))->context()['components'];

        $this->assertSame('[{id: number}]', $shop['live']['fromServer']->items);
    }

    public function testAFormInALiveComponentPostsToThePage(): void
    {
        $this->write([
            'src/components/Order.mor' => "<Server>\n  prop array \$sent;\n  prop array \$wrong;\n</Server>\n<Live>\n  fromServer sent: {name: text}, wrong: {name: text};\n  state name = sent.name ?? '';\n</Live>\n"
                . "<form method=\"post\" action=\"/\"><input name=\"name\" aria-label=\"Name\" bind:value={name}><p>{wrong.name}</p><button disabled={name == ''}>Send</button></form>\n",
            'src/pages/index.mor' => "<Server>\n  function submit(Request \$request) { invalid(['name' => 'Too short']); }\n  function head(Head \$head): void { \$head->title('Order'); \$head->description('Order it.'); }\n</Server>\n<h1>Order</h1>\n<Order sent={\$old} wrong={\$errors} client=\"load\" />\n",
        ]);

        $first = (new Builder($this->root))->answer('/');
        $again = (new Builder($this->root))->answer('/', ['name' => 'Al']);

        $this->assertSame([], array_map(fn ($p) => "$p->file:$p->line $p->message", $first["problems"]));
        $this->assertSame([], $again['problems']);
        $this->assertSame(422, $again['status']);
        $this->assertStringContainsString('value="Al"', $again['body']);
        $this->assertStringContainsString('Too short', $again['body']);
    }

    public function testAHeadingThatStartsHiddenByIfIsAWarning(): void
    {
        $component = "<Live>\n  state open = false;\n  state shown = true;\n</Live>\n<div><button on:click={open = !open}>More</button>\n{#if open}<section><h2>Prices</h2></section>{/if}\n{#if shown}<h2>Here</h2>{/if}</div>\n";
        $this->write(['src/components/More.mor' => $component, 'src/pages/index.mor' => self::HEAD . '<More client="load" />']);

        $warnings = array_values(array_filter((new Builder($this->root))->check(), fn ($p) => $p->code === 'W006'));

        $this->assertCount(1, $warnings);
        $this->assertSame(['src/components/More.mor', 6], [$warnings[0]->file, $warnings[0]->line]);
    }

    public function testASiteWithoutLiveComponentsGetsNoNewFiles(): void
    {
        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->assertSame(['runtime'], $this->scripts());
    }

    public function testBuildsStaticallyUnderAFolderInTheSitesLanguage(): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test/shop', 'name' => 'Site', 'image' => '/share.svg', 'language' => 'pt-BR'];",
            'src/components/Total.mor' => self::COUNTER,
            'src/pages/index.mor' => self::HEAD . '<Total client="load" />',
        ]);

        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->assertSame(['live', 'ops', 'runtime', 'total'], $this->scripts());
        $html = file_get_contents("{$this->root}/dist/public/index.html");
        $this->assertStringContainsString('data-island="/shop/_mortise/total-', $html);
        $this->assertStringContainsString("€\u{a0}2,50", $html);
        $this->assertStringContainsString('href="/shop/x"', $html);
        $module = file_get_contents(glob("{$this->root}/dist/public/_mortise/total-*.js")[0]);
        $this->assertStringContainsString('"pt-BR"', $module);
        $this->assertStringContainsString("from './ops-", $module);
    }

    public function testNestedComponentsBuildStaticallyUnderAFolder(): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test/shop', 'name' => 'Site', 'image' => '/share.svg'];",
            'src/components/Total.mor' => self::COUNTER,
            'src/components/Both.mor' => "<Live>\n  state n = 0;\n</Live>\n<div><Total />{#if n > 0}<Total />{/if}<button on:click={n += 1}>b</button></div>\n",
            'src/pages/index.mor' => self::HEAD . '<Both client="load" />',
        ]);

        $this->assertSame([], (new Builder($this->root, true))->build());
        $this->assertSame(['both', 'live', 'ops', 'runtime', 'total'], $this->scripts());
        $html = file_get_contents("{$this->root}/dist/public/index.html");
        $this->assertSame(1, substr_count($html, 'data-island'));
        $this->assertStringContainsString('href="/shop/x"', $html);
        $module = file_get_contents(glob("{$this->root}/dist/public/_mortise/both-*.js")[0]);
        preg_match("~from '\./(total-[0-9a-f]+\.js)'~", $module, $import);
        $this->assertFileExists("{$this->root}/dist/public/_mortise/{$import[1]}");
    }
}
