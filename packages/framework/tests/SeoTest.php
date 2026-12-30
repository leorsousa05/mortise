<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Http\App;
use Mortise\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;

final class SeoTest extends SiteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test/', 'name' => 'Café & Co', 'language' => 'en', 'image' => '/share picture.svg'];",
            'public/share picture.svg' => '<svg/>', 'public/own.svg' => '<svg/>',
            'pages/index.mor' => self::page('Home'),
        ]);
    }

    /** head() is on line 2, so that is where wrong input is reported. */
    private static function page(string $title, string $head = '', string $declare = '', string $markup = ''): string
    {
        return "<server>\n$declare function head(Head \$head): void { \$head->title('$title'); \$head->description('About $title'); $head }\n</server>\n<p>x</p>$markup";
    }

    private function get(string $path, array $query = []): string
    {
        $response = (new App("{$this->root}/dist/private"))->kernel()->handle(new Request('GET', $path, $query));
        $this->assertContains($response->status, [200, 404], $path);

        return $response->body;
    }

    private function build(array $files = []): void
    {
        $this->write($files);
        $this->assertSame([], (new Builder($this->root))->build());
    }

    private function assertRefused(string $call): void
    {
        $this->write(['pages/index.mor' => self::page('Home', $call)]);
        $found = array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->build());
        $this->assertSame([['E024', 'pages/index.mor', 2]], $found, $call);
    }

    public function testAPageGetsItsCanonicalAndShareTags(): void
    {
        $this->build(['pages/café.mor' => self::page('Menu "A"')]);
        $body = $this->get('/caf%C3%A9', ['x' => '1']);
        foreach ([
            '<link rel="canonical" href="https://site.test/caf%C3%A9">',
            '<meta property="og:title" content="Menu &quot;A&quot;">',
            '<meta property="og:description" content="About Menu &quot;A&quot;">',
            '<meta property="og:url" content="https://site.test/caf%C3%A9">',
            '<meta property="og:type" content="website">',
            '<meta property="og:site_name" content="Café &amp; Co">',
            '<meta property="og:image" content="https://site.test/share%20picture.svg">',
            '<meta name="twitter:card" content="summary_large_image">',
        ] as $tag) {
            $this->assertSame(1, substr_count($body, $tag), $tag);
        }
        $this->assertSame($body, $this->get('/c%61f%C3%A9'));
        // What the build saved is what a live render gives.
        $this->assertSame($body, file_get_contents(glob("{$this->root}/dist/public/_html/*/café/index.html")[0]));
        $this->assertStringContainsString('href="https://site.test/"', $this->get('/'));
    }

    public function testThePagesOwnValuesWin(): void
    {
        $this->build(['pages/a.mor' => self::page('A', "\$head->canonical('/b'); \$head->meta('OG:Title', 'Mine'); \$head->meta('og:image', '/own.svg');")]);
        $body = $this->get('/a');
        $this->assertStringContainsString('<link rel="canonical" href="https://site.test/b">', $body);
        $this->assertStringContainsString('<meta property="og:url" content="https://site.test/b">', $body);
        $this->assertStringContainsString('content="https://site.test/own.svg"', $body);
        $this->assertSame([1, 0], [substr_count(strtolower($body), 'og:title'), substr_count($body, 'share%20picture')]);
    }

    public function testHiddenAnd404PagesGetNothing(): void
    {
        $this->build(['pages/a.mor' => self::page('A', "\$head->meta('robots', 'noindex');"), 'pages/404.mor' => self::page('Lost')]);
        foreach (['/a', '/nope'] as $path) {
            $this->assertDoesNotMatchRegularExpression('/canonical|og:|twitter:|ld\+json/', $this->get($path), $path);
        }
    }

    public function testRobotsNoneHidesAPageAndItsPreviewSettingDoesNot(): void
    {
        $this->build([
            'pages/a.mor' => self::page('A', "\$head->meta('robots', 'None');"),
            'pages/b.mor' => self::page('B', "\$head->meta('robots', 'max-image-preview:none');"),
        ]);
        $this->assertStringNotContainsString('canonical', $this->get('/a'));
        $this->assertStringContainsString('canonical', $this->get('/b'));
        $sitemap = file_get_contents("{$this->root}/dist/public/sitemap.xml");
        $this->assertStringNotContainsString('/a<', $sitemap);
        $this->assertStringContainsString('/b<', $sitemap);
    }

    public function testAnEmptyOrUnsafeCanonicalIsNotShared(): void
    {
        $this->build([
            'pages/a.mor' => self::page('A', "\$head->canonical('');"),
            'pages/b.mor' => self::page('B', "\$head->canonical('javascript:alert(1)');"),
        ]);
        $this->assertStringContainsString('<link rel="canonical" href="https://site.test/a">', $this->get('/a'));
        $this->assertStringNotContainsString('javascript', $this->get('/b'));
        $this->assertStringNotContainsString('og:url', $this->get('/b'));
    }

    public function testASentValueIsCutShortInTheLog(): void
    {
        $this->build(['pages/live.mor' => self::page('Live', "\$head->meta('og:image', request()->param('p'));", 'dynamic;')]);
        $before = ini_set('error_log', "{$this->root}/log");
        try {
            $this->get('/live', ['p' => str_repeat('a', 100000)]);
        } finally {
            ini_set('error_log', $before);
        }
        $this->assertLessThan(1000, filesize("{$this->root}/log"));
    }

    public function testASiteWithOnlyAUrlStillBuilds(): void
    {
        $this->build(['config/site.php' => "<?php return ['url' => 'https://site.test'];"]);
        $body = $this->get('/');
        $this->assertStringContainsString('<meta name="twitter:card" content="summary">', $body);
        $this->assertDoesNotMatchRegularExpression('/og:image|og:site_name|ld\+json/', $body);
    }

    public function testAWrongPictureIsReportedWhereItIsWritten(): void
    {
        foreach (['own.svg', '/gone.svg', '//cdn.test/a.jpg', ''] as $picture) {
            $this->assertRefused("\$head->meta('og:image', '$picture');");
        }
        $this->build(['pages/index.mor' => self::page('Home', "\$head->meta('og:image', 'https://cdn.test/a.jpg');")]);
    }

    public function testOnALivePageAWrongPictureIsLoggedAndLeftOut(): void
    {
        $this->build(['pages/live.mor' => self::page('Live', "\$head->meta('og:image', request()->param('p'));", 'dynamic;')]);
        $before = ini_set('error_log', "{$this->root}/log");
        try {
            $body = $this->get('/live', ['p' => '/gone.svg']);
        } finally {
            ini_set('error_log', $before);
        }
        $this->assertStringContainsString('share%20picture.svg', $body);
        $this->assertStringContainsString('"/gone.svg"', file_get_contents("{$this->root}/log"));
    }

    /** @return array<string, array> by @type */
    private function ld(string $html): array
    {
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);
        $found = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $m[1]);
        $this->assertCount(count($found), $types = array_column($found, null, '@type'), 'a type is repeated');

        return $types;
    }

    /** @return list<array{string, string}> */
    private function trail(string $path): array
    {
        return array_map(fn (array $i) => [$i['name'], $i['item']], $this->ld($this->get($path))['BreadcrumbList']['itemListElement'] ?? []);
    }

    public function testTheHomePageDescribesTheSite(): void
    {
        $this->build();
        $this->assertSame([
            'WebSite' => ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Café & Co', 'url' => 'https://site.test/', 'inLanguage' => 'en'],
            'Organization' => ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Café & Co', 'url' => 'https://site.test/'],
        ], $this->ld($this->get('/')));
    }

    public function testBreadcrumbsListOnlyParentsThatExist(): void
    {
        $paths = fn (string $list) => "static function paths(): array { return [$list]; }";
        $this->build([
            'pages/help/opening-hours/index.mor' => self::page('When we open'),
            'pages/help/opening-hours/holidays.mor' => self::page('Holidays </script>'),
            'pages/shop/[cat]/index.mor' => self::page('Category', '', 'prop string $cat; ' . $paths("['cat' => 'shoes']")),
            'pages/shop/[cat]/[item].mor' => self::page('Item', '', 'prop string $cat; prop string $item; ' . $paths("['cat' => 'shoes', 'item' => 'red'], ['cat' => 'hats', 'item' => 'top']")),
        ]);
        $home = ['Café & Co', 'https://site.test/'];
        $this->assertSame([$home, ['Opening hours', 'https://site.test/help/opening-hours'], ['Holidays </script>', 'https://site.test/help/opening-hours/holidays']], $this->trail('/help/opening-hours/holidays'));
        $this->assertSame([$home, ['Shoes', 'https://site.test/shop/shoes'], ['Item', 'https://site.test/shop/shoes/red']], $this->trail('/shop/shoes/red'));
        $this->assertSame([$home, ['Item', 'https://site.test/shop/hats/top']], $this->trail('/shop/hats/top'));
        // Known while building too, not only live.
        $this->assertStringContainsString('"Shoes"', file_get_contents(glob("{$this->root}/dist/public/_html/*/shop/shoes/red/index.html")[0]));
    }

    public function testAParentThatMayNotBeThereIsLeftOut(): void
    {
        $this->build([
            'pages/u/[id].mor' => self::page('User', '', 'prop string $id; dynamic; static function sample(): array { return ["id" => "1"]; } function load() { $this->id === "1" || notFound(); }'),
            'pages/u/[id]/posts.mor' => self::page('Posts', '', 'prop string $id; dynamic;'),
        ]);
        $this->assertSame([['Café & Co', 'https://site.test/'], ['Posts', 'https://site.test/u/zzz/posts']], $this->trail('/u/zzz/posts'));
    }

    public function testAPageCanWriteItsOwnTrail(): void
    {
        $this->build(['pages/a.mor' => self::page('A', "\$head->breadcrumbs(['Start' => '/', '2024' => '/a']);")]);
        $this->assertSame([['Start', 'https://site.test/'], ['2024', 'https://site.test/a']], $this->trail('/a'));
        foreach (['[]', "['X' => '/a?tag=x']", "['X' => '/a#top']", "['X' => 'about']", "['' => '/']", "['/a']", 'null'] as $trail) {
            $this->assertRefused("\$head->breadcrumbs($trail);");
        }
    }

    public function testHandWrittenDataReplacesTheSameType(): void
    {
        $this->build(['pages/index.mor' => self::page('Home', "\$head->jsonLd(['@context' => 'https://schema.org', '@graph' => [['@type' => ['WebSite', 'Thing'], 'name' => 'Mine']]]);")]);
        $body = $this->get('/');
        $this->assertSame([1, 1], [substr_count($body, '"WebSite"'), substr_count($body, '"Organization"')]);
    }
}
