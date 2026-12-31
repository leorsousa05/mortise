<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use PHPUnit\Framework\Attributes\DataProvider;

final class CheckTest extends SiteTestCase
{
    private function check(): array
    {
        return array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->check());
    }

    public function testACleanSiteHasNothingToReportAndNoDist(): void
    {
        $this->write([
            'public/a.pdf' => 'x', 'public/docs/index.html' => 'x',
            'pages/blog/[slug].mor' => "<server>\nprop string \$slug; static function paths(): array { return [['slug' => 'café']]; }\nfunction head(Head \$head): void { \$head->title('Blog'); \$head->description('Blog'); }\n</server>\n<p>{\$slug}</p>",
            'pages/u/[id].mor' => "<server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 1]; }\nfunction head(Head \$head): void { \$head->title('User'); \$head->description('User'); }\n</server>\n<p>{\$id}</p>",
            'pages/thanks.mor' => "<server>dynamic; function load() { redirect('/'); }</server>x",
            'pages/about.mor' => self::HEAD . '<a href="/a.pdf">1</a><a href="/docs/">2</a><a href="blog/caf%C3%A9?x=1#top">3</a><a href="/u/7">4</a>'
                . '<a href="https://site.test/about/">5</a><a href="//other.test/x">6</a><a href="mailto:a@b.test">7</a><a href="#here">8</a><a href="/sitemap.xml">9</a>'
                . '<form action="/about"></form><!-- <a href="/gone"> --><img alt="" src="/a.pdf">',
        ]);
        $this->assertSame([], $this->check());
        $this->assertFileDoesNotExist("{$this->root}/dist");
        $this->assertSame([], glob("{$this->root}/dist*"));
    }

    public function testReasonableThingsAreNotReported(): void
    {
        $this->write([
            'layouts/main.mor' => '<!doctype html><html lang="en"><head><meta content="x" name="description"></head><body><slot /></body></html>',
            'pages/index.mor' => "<server>\nstate int \$n;\nstate int \$m;\nfunction load() { ['n' => \$this->n] = ['n' => 1]; foreach ([1] as \$this->m) {} }\nfunction head(Head \$head): void { \$head->title('T'); \$head->jsonLd(['@context' => 'https://schema.org', '@type' => 'Thing', 'name' => str_repeat('a', 3000000)]); }\n</server>\n<template><img src=\"/gone.png\"></template>{\$n}{\$m}",
        ]);
        $this->assertSame([], $this->check());
    }

    public function testCallsThatExistAreNotReported(): void
    {
        $this->write(['pages/s.mor' => "<server>\nfunction submit(Request \$r)\n{\n    if (function_exists('not_here')) { not_here(); }\n    \$a = array_map(fn (\$x) => \\strlen(\$x), [new \\ArrayObject(), \\DateTime::createFromFormat('Y', '1')?->format('Y'), \$this->name()]);\n    invalid([]); redirect('/');\n}\nfunction name(): string { return ''; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</server>x"]);
        $this->assertSame([], $this->check());
    }

    public function testValidCodeAndCssThatOnlyLookWrongAreNotReported(): void
    {
        $this->write([
            'components/C.mor' => "<server>\nfunction load()\n{\n    if (function_exists(\"no_a\")) no_a();\n    if (function_exists('\\no_b')) \\no_b();\n    if (is_callable('no_c')) no_c();\n    \$o = new class { public function &items(): array { static \$a = []; return \$a; } };\n    \$f = fn (#[\\SensitiveParameter('a')] \$x) => 1;\n}\n</server>\n<i></i>\n<style>\na[href$=\":global\"] {} [data-x=':deep'] {} .md\\:deep {} .hover\\:global {}\n</style>\n",
            'pages/index.mor' => self::HEAD . '<C />',
        ]);
        $this->assertSame([], $this->check());
    }

    public function testGoodSeoIsNotReported(): void
    {
        $page = fn (string $more, string $markup = '') => "<server>\nfunction head(Head \$head): void { \$head->title('Same'); \$head->description('Same'); $more }\n</server>\n$markup";
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'S', 'language' => 'EN', 'image' => '/share.svg'];",
            'pages/index.mor' => $page("\$head->faq(['What is \"A & B\"?' => 'x']); \$head->jsonLd(['@context' => 'https://schema.org', '@graph' => []]);", "<h2>What is\n <em>&quot;A &amp;&nbsp;B&quot;</em>?</h2>"),
            'pages/two.mor' => $page("\$head->meta('robots', 'noindex');"),
            'pages/404.mor' => $page(''),
        ]);
        $this->assertSame([], $this->check());
    }

    public function testCopiesRegionsAndTypographyAreNotReported(): void
    {
        $page = fn (string $more, string $markup = '') => "<server>\nfunction head(Head \$head): void { \$head->title('Same'); \$head->description('Same'); $more }\n</server>\n$markup";
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'S', 'language' => 'en', 'image' => '/share.svg'];",
            'layouts/main.mor' => '<html lang="en-GB"><head></head><body><slot /></body></html>',
            'pages/index.mor' => $page("\$head->faq([\"What's new?\" => 'x', 'Ouvert ?' => 'y']);", '<p>What&rsquo;s new? Ouvert&#8239;?</p>'),
            'pages/print.mor' => $page("\$head->canonical('/');"),
        ]);
        $this->assertSame([], $this->check());
    }

    public function testRelativeLinksFollowTheBaseElement(): void
    {
        $this->write(['public/a.pdf' => 'x', 'layouts/main.mor' => '<html lang="en"><head><base href="/"></head><body><slot /></body></html>', 'pages/x/y.mor' => self::HEAD . '<a href="a.pdf">a</a>']);
        $this->assertSame([], $this->check());
    }

    public function testMissingAltPointsAtTheImageThatLacksIt(): void
    {
        $this->write(['public/a.svg' => '<svg/>', 'pages/index.mor' => self::HEAD . "<img alt=\"\" src=\"/a.svg\">\n<img src=\"/a.svg\">"]);
        $this->assertSame([['E019', 'pages/index.mor', 5]], $this->check());
    }

    public static function broken(): array
    {
        $page = fn (string $markup) => ['pages/index.mor' => self::HEAD . $markup];

        $head = fn (string $title, string $description, string $more = '') => "<server>\nfunction head(Head \$head): void { \$head->title('$title'); \$head->description('$description'); $more }\n</server>\n<p>x</p>";
        $config = fn (string $more) => ['config/site.php' => "<?php return ['url' => 'https://site.test'$more];"];

        return [
            'same title twice' => [['pages/index.mor' => $head('T', 'A'), 'pages/two.mor' => $head('T', 'B')], 'E025', 'pages/two.mor', 1],
            'same description twice' => [['pages/index.mor' => $head('A', 'D'), 'pages/two.mor' => $head('B', 'D')], 'W002', 'pages/two.mor', 1],
            'no language in the layout' => [['layouts/main.mor' => '<html><head></head><body><slot /></body></html>'], 'E026', 'pages/index.mor', 1],
            'another language than the site' => [$config(", 'name' => 'S', 'image' => '/share.svg', 'language' => 'pt'"), 'E026', 'pages/index.mor', 1],
            'JSON-LD without a context' => [['pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@type' => 'Event']);")], 'E027', 'pages/index.mor', 1],
            'JSON-LD without a type' => [['pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@context' => 'https://schema.org']);")], 'E027', 'pages/index.mor', 1],
            'question that is not on the page' => [['pages/index.mor' => $head('T', 'D', "\$head->faq(['Open today?' => 'Yes']);")], 'W004', 'pages/index.mor', 1],
            'hidden question as a single entry' => [['pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@context' => 'https://schema.org', '@type' => ['FAQPage'], 'mainEntity' => ['@type' => 'Question', 'name' => 'Gone?']]);")], 'W004', 'pages/index.mor', 1],
            'site without a name' => [$config(", 'image' => '/share.svg'"), 'W005', 'config/site.php', 1],
            'site without a picture' => [$config(", 'name' => 'S'") + ['pages/two.mor' => self::HEAD], 'W003', 'config/site.php', 1],
            'configured picture that is gone' => [$config(", 'name' => 'S', 'image' => '/gone.png'"), 'E017', 'config/site.php', 1],
            'syntax' => [['pages/index.mor' => "\n{\$a"], 'E006', 'pages/index.mor', 2],
            'unknown component' => [$page('<Nope />'), 'E011', 'pages/index.mor', 4],
            'missing prop' => [['components/Hero.mor' => '<server>prop string $title;</server>{$title}'] + $page('<Hero />'), 'E012', 'pages/index.mor', 4],
            'wrong prop type' => [['components/Hero.mor' => '<server>prop int $n;</server>{$n}'] + $page('<Hero n={"a"} />'), 'E032', 'pages/index.mor', 4],
            'load() throws' => [['pages/x.mor' => "<server>dynamic;\nfunction load() { throw new \\Exception('no'); }</server>x"], 'E032', 'pages/x.mor', 2],
            'no title' => [['pages/index.mor' => "<server>function head(Head \$head): void { \$head->description('D'); }</server>x"], 'E018', 'pages/index.mor', 1],
            'no description' => [['pages/index.mor' => "<server>function head(Head \$head): void { \$head->title('T'); }</server>x"], 'E018', 'pages/index.mor', 1],
            'two titles' => [['layouts/main.mor' => '<html lang="en"><head><title>L</title></head><body><slot /></body></html>'], 'E018', 'pages/index.mor', 1],
            'img without alt' => [['public/a.svg' => '<svg/>'] + $page("\n<img src=\"/a.svg\">"), 'E019', 'pages/index.mor', 5],
            'broken link' => [$page("\n\n<a href=\"/gone\">x</a>"), 'E020', 'pages/index.mor', 6],
            'broken image' => [$page("\n<img alt=\"\" src=\"/gone.png\">"), 'E020', 'pages/index.mor', 5],
            'slug not in paths()' => [['pages/b/[s].mor' => "<server>\nprop string \$s; static function paths(): array { return []; }</server>x"] + $page('<a href="/b/no">x</a>'), 'E020', 'pages/index.mor', 4],
            'bad route parameter' => [['pages/b/[s].mor' => '<server>dynamic;</server>x'], 'E017', 'pages/b/[s].mor', 1],
            'same keyframes twice' => [[
                'components/A.mor' => "<i></i>\n<style>\n@keyframes spin { to { opacity: 0 } }\n</style>\n",
                'components/B.mor' => "<i></i>\n<style>\n@keyframes spin { to { opacity: 1 } }\n</style>\n",
            ], 'E021', 'components/B.mor', 3],
            'state never set' => [$page("") + ['components/S.mor' => "<server>\nstate int \$n;\n</server>\n<i></i>"], 'E022', 'components/S.mor', 2],
            'missing function in submit()' => [['pages/s.mor' => "<server>\nfunction submit(Request \$r)\n{\n    no_such_function(1);\n}\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</server>x"], 'E023', 'pages/s.mor', 4],
            'missing function in a branch' => [$page("\n{#if false}{no_such_function()}{/if}"), 'E023', 'pages/index.mor', 5],
            'dynamic in a component' => [['components/C.mor' => "<server>\ndynamic;\n</server>\n<i></i>"], 'E003', 'components/C.mor', 1],
            'layout chosen by a component' => [['components/C.mor' => "<server>\nlayout main;\n</server>\n<i></i>"], 'E003', 'components/C.mor', 1],
            ':global in CSS' => [['components/C.mor' => "<i></i>\n<style>\n:global(body) { margin: 0 }\n</style>\n"], 'E014', 'components/C.mor', 2],
            'own index.php in public' => [['public/index.php' => 'x'], 'E017', 'public/index.php', 1],
            'sample() of the wrong type' => [['pages/u/[id].mor' => "<server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 'abc']; }\n</server>x"], 'E017', 'pages/u/[id].mor', 1],
            'sample() not found' => [['pages/u/[id].mor' => "<server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 1]; }\nfunction load() { notFound(); }\n</server>x"], 'E017', 'pages/u/[id].mor', 1],
            'TypeError of the site\'s own class' => [['app/TakesAnInt.php' => '<?php class TakesAnInt { public function __construct(int $n) {} }', 'components/C.mor' => "<server>\nfunction load() {\nnew \\TakesAnInt([]);\n}\n</server>\n<i></i>"] + $page('<C />'), 'E032', 'components/C.mor', 3],
            'broken stylesheet' => [$page("\n<link rel=\"stylesheet\" href=\"/gone.css\">"), 'E020', 'pages/index.mor', 5],
            'broken video poster' => [$page("\n<video poster=\"/gone.jpg\"></video>"), 'E020', 'pages/index.mor', 5],
            'hidden file' => [['public/.env' => 'x'] + $page("\n<a href=\"/.env\">x</a>"), 'E020', 'pages/index.mor', 5],
            'text for an int parameter' => [['pages/u/[id].mor' => '<server>prop int $id; dynamic; static function sample(): array { return ["id" => 1]; } function head(Head $head): void { $head->title("T"); $head->description("D"); }</server>x'] + $page("\n<a href=\"/u/abc\">x</a>"), 'E020', 'pages/index.mor', 5],
            'form to a page without submit()' => [$page("\n<form method=\"post\"></form>"), 'E020', 'pages/index.mor', 1],
            'dynamic route without sample()' => [['pages/u/[id].mor' => '<server>prop int $id; dynamic;</server>{$id}'], 'W001', 'pages/u/[id].mor', 1],
        ];
    }

    #[DataProvider('broken')]
    public function testReports(array $files, string $code, string $file, int $line): void
    {
        $this->write($files);
        $found = (new Builder($this->root))->check();
        $this->assertSame([[$code, $file, $line]], array_map(fn ($d) => [$d->code, $d->file, $d->line], $found), json_encode($found));
    }

    public function testABrokenLinkInTheLayoutIsReportedOnce(): void
    {
        $this->write(['layouts/main.mor' => '<html lang="en"><head></head><body><a href="/gone">x</a><slot /></body></html>', 'pages/two.mor' => self::HEAD]);
        $this->assertSame([['E020', 'layouts/main.mor', 1]], $this->check());
    }

    public function testStateSetInLoadIsFineAndNoindexNeedsNoDescription(): void
    {
        $this->write(['pages/index.mor' => "<server>\nstate int \$n;\nfunction load() { \$this->n = 1; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->meta('robots', 'noindex'); }\n</server>\n{\$n}"]);
        $this->assertSame([], $this->check());
    }
}
