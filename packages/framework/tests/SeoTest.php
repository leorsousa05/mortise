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
            'src/pages/index.mor' => self::page('Home'),
        ]);
    }

    /** head() is on line 2, so that is where wrong input is reported. */
    private static function page(string $title, string $head = '', string $declare = '', string $markup = ''): string
    {
        return "<Server>\n$declare function head(Head \$head): void { \$head->title('$title'); \$head->description('About $title'); $head }\n</Server>\n<p>x</p>$markup";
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
        $this->write(['src/pages/index.mor' => self::page('Home', $call)]);
        $found = array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->build());
        $this->assertSame([['E024', 'src/pages/index.mor', 2]], $found, $call);
    }

    public function testAPageGetsItsCanonicalAndShareTags(): void
    {
        $this->build(['src/pages/café.mor' => self::page('Menu "A"')]);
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
        $this->build(['src/pages/a.mor' => self::page('A', "\$head->canonical('/b'); \$head->meta('OG:Title', 'Mine'); \$head->meta('og:image', '/own.svg');")]);
        $body = $this->get('/a');
        $this->assertStringContainsString('<link rel="canonical" href="https://site.test/b">', $body);
        $this->assertStringContainsString('<meta property="og:url" content="https://site.test/b">', $body);
        $this->assertStringContainsString('content="https://site.test/own.svg"', $body);
        $this->assertSame([1, 0], [substr_count(strtolower($body), 'og:title'), substr_count($body, 'share%20picture')]);
    }

    public function testHiddenAnd404PagesGetNothing(): void
    {
        $this->build(['src/pages/a.mor' => self::page('A', "\$head->meta('robots', 'noindex');"), 'src/pages/404.mor' => self::page('Lost')]);
        foreach (['/a', '/nope'] as $path) {
            $this->assertDoesNotMatchRegularExpression('/canonical|og:|twitter:|ld\+json/', $this->get($path), $path);
        }
    }

    public function testRobotsNoneHidesAPageAndItsPreviewSettingDoesNot(): void
    {
        $this->build([
            'src/pages/a.mor' => self::page('A', "\$head->meta('robots', 'None');"),
            'src/pages/b.mor' => self::page('B', "\$head->meta('robots', 'max-image-preview:none');"),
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
            'src/pages/a.mor' => self::page('A', "\$head->canonical('');"),
            'src/pages/b.mor' => self::page('B', "\$head->canonical('javascript:alert(1)');"),
        ]);
        $this->assertStringContainsString('<link rel="canonical" href="https://site.test/a">', $this->get('/a'));
        $this->assertStringNotContainsString('javascript', $this->get('/b'));
        $this->assertStringNotContainsString('og:url', $this->get('/b'));
    }

    public function testASentValueIsCutShortInTheLog(): void
    {
        $this->build(['src/pages/live.mor' => self::page('Live', "\$head->meta('og:image', request()->param('p'));", 'dynamic;')]);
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
        $this->build(['src/pages/index.mor' => self::page('Home', "\$head->meta('og:image', 'https://cdn.test/a.jpg');")]);
    }

    public function testOnALivePageAWrongPictureIsLoggedAndLeftOut(): void
    {
        $this->build(['src/pages/live.mor' => self::page('Live', "\$head->meta('og:image', request()->param('p'));", 'dynamic;')]);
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
            'src/pages/help/opening-hours/index.mor' => self::page('When we open'),
            'src/pages/help/opening-hours/holidays.mor' => self::page('Holidays </script>'),
            'src/pages/shop/[cat]/index.mor' => self::page('Category', '', 'prop string $cat; ' . $paths("['cat' => 'shoes']")),
            'src/pages/shop/[cat]/[item].mor' => self::page('Item', '', 'prop string $cat; prop string $item; ' . $paths("['cat' => 'shoes', 'item' => 'red'], ['cat' => 'hats', 'item' => 'top']")),
        ]);
        $home = ['Café & Co', 'https://site.test/'];
        $this->assertSame([$home, ['Opening hours', 'https://site.test/help/opening-hours'], ['Holidays </script>', 'https://site.test/help/opening-hours/holidays']], $this->trail('/help/opening-hours/holidays'));
        $this->assertSame([$home, ['Shoes', 'https://site.test/shop/shoes'], ['Item', 'https://site.test/shop/shoes/red']], $this->trail('/shop/shoes/red'));
        $this->assertSame([$home, ['Item', 'https://site.test/shop/hats/top']], $this->trail('/shop/hats/top'));
        // Known while building too, not only live.
        $this->assertStringContainsString('"Shoes"', file_get_contents(glob("{$this->root}/dist/public/_html/*/shop/shoes/red/index.html")[0]));
    }

    public function testABreadcrumbDoesNotRepeatTheNameOfTheSite(): void
    {
        $this->build([
            'src/pages/a.mor' => self::page('Prices | Café & Co'),
            'src/pages/b.mor' => self::page('Visit - Café & Co'),
            'src/pages/c.mor' => self::page('Team · Café & Co'),
            'src/pages/d.mor' => self::page('About Café & Co'),
            'src/pages/e.mor' => self::page('Café & Co'),
        ]);
        foreach (['a' => 'Prices', 'b' => 'Visit', 'c' => 'Team', 'd' => 'About Café & Co', 'e' => 'Café & Co'] as $page => $name) {
            $this->assertSame($name, $this->trail("/$page")[1][0]);
        }
    }

    public function testLocalBusinessMayHaveNoPostcodeOrCountry(): void
    {
        $this->build(['src/pages/index.mor' => self::page('Home', "\$head->localBusiness(street: 'Rua A 1', city: 'Porto');")]);
        $this->assertSame(['@type' => 'PostalAddress', 'streetAddress' => 'Rua A 1', 'addressLocality' => 'Porto'], $this->ld($this->get('/'))['LocalBusiness']['address']);
    }

    public function testAParentThatMayNotBeThereIsLeftOut(): void
    {
        $this->build([
            'src/pages/u/[id].mor' => self::page('User', '', 'prop string $id; dynamic; static function sample(): array { return ["id" => "1"]; } function load() { $this->id === "1" || notFound(); }'),
            'src/pages/u/[id]/posts.mor' => self::page('Posts', '', 'prop string $id; dynamic;'),
        ]);
        $this->assertSame([['Café & Co', 'https://site.test/'], ['Posts', 'https://site.test/u/zzz/posts']], $this->trail('/u/zzz/posts'));
    }

    public function testAPageCanWriteItsOwnTrail(): void
    {
        $this->build(['src/pages/a.mor' => self::page('A', "\$head->breadcrumbs(['Start' => '/', '2024' => '/a']);")]);
        $this->assertSame([['Start', 'https://site.test/'], ['2024', 'https://site.test/a']], $this->trail('/a'));
        foreach (['[]', "['X' => '/a?tag=x']", "['X' => '/a#top']", "['X' => 'about']", "['' => '/']", "['/a']", 'null'] as $trail) {
            $this->assertRefused("\$head->breadcrumbs($trail);");
        }
    }

    public function testHandWrittenDataReplacesTheSameType(): void
    {
        $this->build(['src/pages/index.mor' => self::page('Home', "\$head->jsonLd(['@context' => 'https://schema.org', '@graph' => [['@type' => ['WebSite', 'Thing'], 'name' => 'Mine']]]);")]);
        $body = $this->get('/');
        $this->assertSame([1, 1], [substr_count($body, '"WebSite"'), substr_count($body, '"Organization"')]);
    }

    public function testArticle(): void
    {
        $this->build(['src/pages/a.mor' => self::page('Post', "\$head->article(author: 'Ana', published: '2026-03-01', modified: '2026-03-02T10:00:00+00:00', image: '/own.svg');")]);
        $body = $this->get('/a');
        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'Article', 'headline' => 'Post', 'author' => ['@type' => 'Person', 'name' => 'Ana'],
            'datePublished' => '2026-03-01', 'dateModified' => '2026-03-02T10:00:00+00:00', 'image' => 'https://site.test/own.svg',
            'publisher' => ['@type' => 'Organization', 'name' => 'Café & Co'],
        ], $this->ld($body)['Article']);
        $this->assertStringContainsString('<meta property="og:type" content="article">', $body);
        $this->assertStringContainsString('<meta property="og:image" content="https://site.test/own.svg">', $body);
    }

    public function testProductAndThePageBeatsAComponent(): void
    {
        $this->build([
            'src/components/Card.mor' => "<Server>\nfunction head(Head \$head): void { \$head->product(price: 9, currency: 'USD'); \$head->faq(['2024' => 'Yes']); }\n</Server>\n<i></i>",
            'src/pages/a.mor' => self::page('Bread', "\$head->product(price: 4.5, currency: 'EUR', availability: 'InStock', brand: 'Us'); \$head->faq(['Fresh?' => 'Daily']);", '', '<Card />'),
        ]);
        $data = $this->ld($this->get('/a'));
        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Bread', 'brand' => ['@type' => 'Brand', 'name' => 'Us'],
            'offers' => ['@type' => 'Offer', 'price' => '4.5', 'priceCurrency' => 'EUR', 'availability' => 'https://schema.org/InStock'],
        ], $data['Product']);
        $this->assertSame([
            ['@type' => 'Question', 'name' => 'Fresh?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Daily']],
            ['@type' => 'Question', 'name' => '2024', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes']],
        ], $data['FAQPage']['mainEntity']);
    }

    public function testLocalBusinessReplacesTheOrganization(): void
    {
        $call = "\$head->localBusiness(street: 'Rua A 1', city: 'Porto', postalCode: '4000-001', country: 'PT', phone: '+351 1', hours: ['Mo-Fr 07:00-16:00', 'Sa 08:00-12:00'], type: 'Bakery');";
        $this->build(['src/pages/index.mor' => self::page('Home', $call)]);
        $data = $this->ld($this->get('/'));
        $this->assertSame(['WebSite', 'Bakery'], array_keys($data));
        $this->assertSame([
            '@context' => 'https://schema.org', '@type' => 'Bakery', 'name' => 'Café & Co', 'url' => 'https://site.test/',
            'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Rua A 1', 'addressLocality' => 'Porto', 'postalCode' => '4000-001', 'addressCountry' => 'PT'],
            'telephone' => '+351 1', 'openingHours' => ['Mo-Fr 07:00-16:00', 'Sa 08:00-12:00'],
        ], $data['Bakery']);

        $this->build(['config/site.php' => "<?php return ['url' => 'https://site.test'];"]);
        $this->assertStringNotContainsString('ld+json', $this->get('/'));
    }

    public static function wrongFacts(): array
    {
        $place = "street: 'S', city: 'C', country: 'PT'";

        return array_map(fn (string $call) => [$call], [
            "article(author: ' ', published: '2026-01-01')", "article(author: 'A', published: '2026-02-30')", "article(author: 'A', published: '1 March 2026')",
            "article(author: 'A', published: '2026-01-01', modified: '2026-01-01T10:00')", "article(author: 'A', published: '2026-01-01', image: '/gone.png')",
            "product(price: '12,50', currency: 'EUR')", "product(price: -1, currency: 'EUR')", "product(price: NAN, currency: 'EUR')", "product(price: null, currency: 'EUR')",
            "product(price: 1, currency: 'eur')", "product(price: 1, currency: 'XXX')", "product(price: 1, currency: 'EUR', availability: 'in stock')",
            'faq([])', "faq(['only text'])", "faq(['Q' => 'A', 'stray'])", "faq(array_filter(['', 'a', 'b']))",
            "localBusiness($place, postalCode: '1', type: 'WebSite')", "localBusiness($place, postalCode: '1', type: 'Product')",
            "localBusiness($place, postalCode: '1', hours: 'Mo 09:00-24:59')", "faq(['Q' => ''])", "localBusiness($place, postalCode: 1000)",
            "localBusiness($place, postalCode: '1', hours: 'Mo-Fr 7:00-16:00')", "localBusiness($place, postalCode: '1', type: 'bakery shop')",
        ]);
    }

    #[DataProvider('wrongFacts')]
    public function testWrongFactsAreReportedWhereTheyAreWritten(string $call): void
    {
        $this->assertRefused("\$head->$call;");
    }

    public function testAZeroPriceAndAClosingTimeAtMidnightAreFine(): void
    {
        $this->build(['src/pages/a.mor' => self::page('A', "\$head->product(price: round(-0.001, 2), currency: 'EUR'); \$head->localBusiness(street: 'S', city: 'C', postalCode: '1', country: 'PT', hours: 'Mo-Su 00:00-24:00');")]);
        $data = $this->ld($this->get('/a'));
        $this->assertSame(['0', 'Mo-Su 00:00-24:00'], [$data['Product']['offers']['price'], $data['LocalBusiness']['openingHours']]);
    }

    public function testOnlyTheKindOfAWrongPictureIsLogged(): void
    {
        $this->build(['src/pages/live.mor' => self::page('Live', "\$head->article(author: 'A', published: '2026-01-01', image: [str_repeat('secret', 10000)]);", 'dynamic;')]);
        $before = ini_set('error_log', "{$this->root}/log");
        try {
            $this->get('/live');
        } finally {
            ini_set('error_log', $before);
        }
        $log = file_get_contents("{$this->root}/log");
        $this->assertStringContainsString('array', $log);
        $this->assertStringNotContainsString('secret', $log);
    }

    public function testAMissingValueNeverTakesALivePageDown(): void
    {
        $this->build(['src/pages/live.mor' => self::page('Live', "\$head->product(price: null, currency: 'EUR'); \$head->article(author: null, published: '2026-01-01');", 'dynamic;')]);
        $before = ini_set('error_log', "{$this->root}/log");
        try {
            $body = $this->get('/live');
        } finally {
            ini_set('error_log', $before);
        }
        $this->assertStringContainsString('<p>x</p>', $body);
        $this->assertSame(['BreadcrumbList'], array_keys($this->ld($body)));
        $this->assertStringContainsString('price', file_get_contents("{$this->root}/log"));
    }

    public function testWritesLlmsTxt(): void
    {
        $this->build([
            'src/pages/b.mor' => self::page('A [new]  start'),
            'src/pages/hidden.mor' => self::page('Hidden', "\$head->meta('robots', 'noindex');"),
            'src/pages/live.mor' => self::page('Live', '', 'dynamic;'),
        ]);
        $file = "{$this->root}/dist/public/llms.txt";
        $this->assertSame(
            "# Café & Co\n\n> About Home\n\n## Pages\n\n"
            . "- [A \\[new\\] start](https://site.test/b): About A \\[new\\] start\n"
            . "- [Home](https://site.test/): About Home\n",
            file_get_contents($file)
        );
        $this->build(['public/llms.txt' => 'mine']);
        $this->assertSame('mine', file_get_contents($file));
        unlink("{$this->root}/public/llms.txt");
        $this->build(['config/site.php' => "<?php return ['url' => 'https://site.test'];"]);
        $this->assertFileDoesNotExist($file);
    }

    public function testALinkToLlmsTxtIsFineOnlyWhenItIsWritten(): void
    {
        $this->write(['src/pages/index.mor' => self::page('Home', '', '', '<a href="/llms.txt">x</a>')]);
        $this->assertSame([], (new Builder($this->root))->check());
        $this->write(['config/site.php' => "<?php return ['url' => 'https://site.test'];"]);
        $this->assertSame('E020', (new Builder($this->root))->check()[0]->code);
    }

    public function testAnyNoindexInTheMarkupKeepsAPageOutOfTheLists(): void
    {
        $this->build([
            'src/pages/two.mor' => self::page('Two', '', '', '<meta name="robots" content="noindex"><meta name="robots" content="max-snippet:5">'),
            'src/pages/body.mor' => self::page('Body', '', '', '<meta name="robots" content="noindex">'),
            'src/pages/property.mor' => self::page('Property', '', '', '<meta property="robots" content="noindex">'),
        ]);
        foreach (['sitemap.xml', 'llms.txt'] as $name) {
            $list = file_get_contents("{$this->root}/dist/public/$name");
            $this->assertStringNotContainsString('/two', $list, $name);
            $this->assertStringNotContainsString('/body', $list, $name);
            // Search engines read "name" only.
            $this->assertStringContainsString('/property', $list, $name);
        }
    }

    public function testNoindexWrittenInTheLayoutAddsNothing(): void
    {
        $this->build(['src/layouts/main.mor' => '<!doctype html><html lang="en"><head><meta name="robots" content="noindex"></head><body><slot /></body></html>']);
        $this->assertDoesNotMatchRegularExpression('/canonical|og:|ld\+json/', $this->get('/'));
    }

    public function testACopyIsNotListedAndAnUnencodedCanonicalIsStillItsOwn(): void
    {
        $this->build([
            'src/pages/café.mor' => self::page('Cafe', "\$head->canonical('/café');"),
            'src/pages/print.mor' => self::page('Print', "\$head->canonical('/café');"),
        ]);
        foreach (['sitemap.xml', 'llms.txt'] as $name) {
            $list = file_get_contents("{$this->root}/dist/public/$name");
            $this->assertStringContainsString('/caf%C3%A9', $list, $name);
            $this->assertStringNotContainsString('/print', $list, $name);
        }
    }

    public function testAMissingArgumentDoesNotShowTheBuildFolder(): void
    {
        $this->write(['src/pages/index.mor' => self::page('Home', "\$head->article(author: 'A');")]);
        $found = (new Builder($this->root))->build();
        $this->assertSame(['src/pages/index.mor', 2], [$found[0]->file, $found[0]->line]);
        $this->assertStringContainsString('article()', $found[0]->message);
        $this->assertStringNotContainsString('compiled', $found[0]->message);
    }
}
