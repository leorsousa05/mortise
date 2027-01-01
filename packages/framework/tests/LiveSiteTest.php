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
        $this->write(['components/Shop.mor' => "<Server>\n  prop array \$items;\n</Server>\n<Live>\n  fromServer items: [{id: number}];\n</Live>\n<p></p>\n"]);
        [$shop] = (new Project($this->root))->context()['components'];

        $this->assertSame('[{id: number}]', $shop['live']['fromServer']->items);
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
            'components/Total.mor' => self::COUNTER,
            'pages/index.mor' => self::HEAD . '<Total client="load" />',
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
}
