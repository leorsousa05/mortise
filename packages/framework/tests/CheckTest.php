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
            'src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug; static function paths(): array { return [['slug' => 'café']]; }\nfunction head(Head \$head): void { \$head->title('Blog'); \$head->description('Blog'); }\n</Server>\n<p>{\$slug}</p>",
            'src/pages/u/[id].mor' => "<Server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 1]; }\nfunction head(Head \$head): void { \$head->title('User'); \$head->description('User'); }\n</Server>\n<p>{\$id}</p>",
            'src/pages/thanks.mor' => "<Server>dynamic; function load() { redirect('/'); }</Server>x",
            'src/pages/about.mor' => self::HEAD . '<a href="/a.pdf">1</a><a href="/docs/">2</a><a href="blog/caf%C3%A9?x=1#top">3</a><a href="/u/7">4</a>'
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
            'src/layouts/main.mor' => '<!doctype html><html lang="en"><head><meta content="x" name="description"></head><body><slot /></body></html>',
            'src/pages/index.mor' => "<Server>\nstate int \$n;\nstate int \$m;\nfunction load() { ['n' => \$this->n] = ['n' => 1]; foreach ([1] as \$this->m) {} }\nfunction head(Head \$head): void { \$head->title('T'); \$head->jsonLd(['@context' => 'https://schema.org', '@type' => 'Thing', 'name' => str_repeat('a', 3000000)]); }\n</Server>\n<template><img src=\"/gone.png\"></template>{\$n}{\$m}",
        ]);
        $this->assertSame([], $this->check());
    }

    public function testCallsThatExistAreNotReported(): void
    {
        $this->write(['src/pages/s.mor' => "<Server>\nfunction submit(Request \$r)\n{\n    if (function_exists('not_here')) { not_here(); }\n    \$a = array_map(fn (\$x) => \\strlen(\$x), [new \\ArrayObject(), \\DateTime::createFromFormat('Y', '1')?->format('Y'), \$this->name()]);\n    invalid([]); redirect('/');\n}\nfunction name(): string { return ''; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>x"]);
        $this->assertSame([], $this->check());
    }

    public function testValidCodeAndCssThatOnlyLookWrongAreNotReported(): void
    {
        $this->write([
            'src/components/C.mor' => "<Server>\nfunction load()\n{\n    if (function_exists(\"no_a\")) no_a();\n    if (function_exists('\\no_b')) \\no_b();\n    if (is_callable('no_c')) no_c();\n    \$o = new class { public function &items(): array { static \$a = []; return \$a; } };\n    \$f = fn (#[\\SensitiveParameter('a')] \$x) => 1;\n}\n</Server>\n<i></i>\n<style>\na[href$=\":global\"] {} [data-x=':deep'] {} .md\\:deep {} .hover\\:global {}\n</style>\n",
            'src/pages/index.mor' => self::HEAD . '<C />',
        ]);
        $this->assertSame([], $this->check());
    }

    public function testGoodSeoIsNotReported(): void
    {
        $page = fn (string $more, string $markup = '') => "<Server>\nfunction head(Head \$head): void { \$head->title('Same'); \$head->description('Same'); $more }\n</Server>\n$markup";
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'S', 'language' => 'EN', 'image' => '/share.svg'];",
            'src/pages/index.mor' => $page("\$head->faq(['What is \"A & B\"?' => 'x']); \$head->jsonLd(['@context' => 'https://schema.org', '@graph' => []]);", "<h2>What is\n <em>&quot;A &amp;&nbsp;B&quot;</em>?</h2>"),
            'src/pages/two.mor' => $page("\$head->meta('robots', 'noindex');"),
            'src/pages/404.mor' => $page(''),
        ]);
        $this->assertSame([], $this->check());
    }

    public function testCopiesRegionsAndTypographyAreNotReported(): void
    {
        $page = fn (string $more, string $markup = '') => "<Server>\nfunction head(Head \$head): void { \$head->title('Same'); \$head->description('Same'); $more }\n</Server>\n$markup";
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://site.test', 'name' => 'S', 'language' => 'en', 'image' => '/share.svg'];",
            'src/layouts/main.mor' => '<html lang="en-GB"><head></head><body><slot /></body></html>',
            'src/pages/index.mor' => $page("\$head->faq([\"What's new?\" => 'x', 'Ouvert ?' => 'y']);", '<p>What&rsquo;s new? Ouvert&#8239;?</p>'),
            'src/pages/print.mor' => $page("\$head->canonical('/');"),
        ]);
        $this->assertSame([], $this->check());
    }

    public function testRelativeLinksFollowTheBaseElement(): void
    {
        $this->write(['public/a.pdf' => 'x', 'src/layouts/main.mor' => '<html lang="en"><head><base href="/"></head><body><slot /></body></html>', 'src/pages/x/y.mor' => self::HEAD . '<a href="a.pdf">a</a>']);
        $this->assertSame([], $this->check());
    }

    public function testMissingAltPointsAtTheImageThatLacksIt(): void
    {
        $this->write(['public/a.svg' => '<svg/>', 'src/pages/index.mor' => self::HEAD . "<img alt=\"\" src=\"/a.svg\">\n<img src=\"/a.svg\">"]);
        $this->assertSame([['E019', 'src/pages/index.mor', 5]], $this->check());
    }

    public static function broken(): array
    {
        $page = fn (string $markup) => ['src/pages/index.mor' => self::HEAD . $markup];

        $head = fn (string $title, string $description, string $more = '') => "<Server>\nfunction head(Head \$head): void { \$head->title('$title'); \$head->description('$description'); $more }\n</Server>\n<p>x</p>";
        $config = fn (string $more) => ['config/site.php' => "<?php return ['url' => 'https://site.test'$more];"];

        return [
            'same title twice' => [['src/pages/index.mor' => $head('T', 'A'), 'src/pages/two.mor' => $head('T', 'B')], 'E025', 'src/pages/two.mor', 1],
            'same description twice' => [['src/pages/index.mor' => $head('A', 'D'), 'src/pages/two.mor' => $head('B', 'D')], 'W002', 'src/pages/two.mor', 1],
            'no language in the layout' => [['src/layouts/main.mor' => '<html><head></head><body><slot /></body></html>'], 'E026', 'src/pages/index.mor', 1],
            'another language than the site' => [$config(", 'name' => 'S', 'image' => '/share.svg', 'language' => 'pt'"), 'E026', 'src/pages/index.mor', 1],
            'JSON-LD without a context' => [['src/pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@type' => 'Event']);")], 'E027', 'src/pages/index.mor', 1],
            'JSON-LD without a type' => [['src/pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@context' => 'https://schema.org']);")], 'E027', 'src/pages/index.mor', 1],
            'question that is not on the page' => [['src/pages/index.mor' => $head('T', 'D', "\$head->faq(['Open today?' => 'Yes']);")], 'W004', 'src/pages/index.mor', 1],
            'hidden question as a single entry' => [['src/pages/index.mor' => $head('T', 'D', "\$head->jsonLd(['@context' => 'https://schema.org', '@type' => ['FAQPage'], 'mainEntity' => ['@type' => 'Question', 'name' => 'Gone?']]);")], 'W004', 'src/pages/index.mor', 1],
            'site without a name' => [$config(", 'image' => '/share.svg'"), 'W005', 'config/site.php', 1],
            'site without a picture' => [$config(", 'name' => 'S'") + ['src/pages/two.mor' => self::HEAD], 'W003', 'config/site.php', 1],
            'configured picture that is gone' => [$config(", 'name' => 'S', 'image' => '/gone.png'"), 'E017', 'config/site.php', 1],
            'syntax' => [['src/pages/index.mor' => "\n{\$a"], 'E006', 'src/pages/index.mor', 2],
            'unknown component' => [$page('<Nope />'), 'E011', 'src/pages/index.mor', 4],
            'missing prop' => [['src/components/Hero.mor' => '<Server>prop string $title;</Server>{$title}'] + $page('<Hero />'), 'E012', 'src/pages/index.mor', 4],
            'wrong prop type' => [['src/components/Hero.mor' => '<Server>prop int $n;</Server>{$n}'] + $page('<Hero n={"a"} />'), 'E032', 'src/pages/index.mor', 4],
            'load() throws' => [['src/pages/x.mor' => "<Server>dynamic;\nfunction load() { throw new \\Exception('no'); }</Server>x"], 'E032', 'src/pages/x.mor', 2],
            'no title' => [['src/pages/index.mor' => "<Server>function head(Head \$head): void { \$head->description('D'); }</Server>x"], 'E018', 'src/pages/index.mor', 1],
            'no description' => [['src/pages/index.mor' => "<Server>function head(Head \$head): void { \$head->title('T'); }</Server>x"], 'E018', 'src/pages/index.mor', 1],
            'two titles' => [['src/layouts/main.mor' => '<html lang="en"><head><title>L</title></head><body><slot /></body></html>'], 'E018', 'src/pages/index.mor', 1],
            'img without alt' => [['public/a.svg' => '<svg/>'] + $page("\n<img src=\"/a.svg\">"), 'E019', 'src/pages/index.mor', 5],
            'broken link' => [$page("\n\n<a href=\"/gone\">x</a>"), 'E020', 'src/pages/index.mor', 6],
            'broken image' => [$page("\n<img alt=\"\" src=\"/gone.png\">"), 'E020', 'src/pages/index.mor', 5],
            'slug not in paths()' => [['src/pages/b/[s].mor' => "<Server>\nprop string \$s; static function paths(): array { return []; }</Server>x"] + $page('<a href="/b/no">x</a>'), 'E020', 'src/pages/index.mor', 4],
            'bad route parameter' => [['src/pages/b/[s].mor' => '<Server>dynamic;</Server>x'], 'E017', 'src/pages/b/[s].mor', 1],
            'same keyframes twice' => [[
                'src/components/A.mor' => "<i></i>\n<style>\n@keyframes spin { to { opacity: 0 } }\n</style>\n",
                'src/components/B.mor' => "<i></i>\n<style>\n@keyframes spin { to { opacity: 1 } }\n</style>\n",
            ], 'E021', 'src/components/B.mor', 3],
            'state never set' => [$page("") + ['src/components/S.mor' => "<Server>\nstate int \$n;\n</Server>\n<i></i>"], 'E022', 'src/components/S.mor', 2],
            'missing function in submit()' => [['src/pages/s.mor' => "<Server>\nfunction submit(Request \$r)\n{\n    no_such_function(1);\n}\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>x"], 'E023', 'src/pages/s.mor', 4],
            'missing function in a branch' => [$page("\n{#if false}{no_such_function()}{/if}"), 'E023', 'src/pages/index.mor', 5],
            'dynamic in a component' => [['src/components/C.mor' => "<Server>\ndynamic;\n</Server>\n<i></i>"], 'E003', 'src/components/C.mor', 1],
            'layout chosen by a component' => [['src/components/C.mor' => "<Server>\nlayout main;\n</Server>\n<i></i>"], 'E003', 'src/components/C.mor', 1],
            ':global in CSS' => [['src/components/C.mor' => "<i></i>\n<style>\n:global(body) { margin: 0 }\n</style>\n"], 'E014', 'src/components/C.mor', 2],
            'own index.php in public' => [['public/index.php' => 'x'], 'E017', 'public/index.php', 1],
            'sample() of the wrong type' => [['src/pages/u/[id].mor' => "<Server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 'abc']; }\n</Server>x"], 'E017', 'src/pages/u/[id].mor', 1],
            'sample() not found' => [['src/pages/u/[id].mor' => "<Server>\nprop int \$id; dynamic; static function sample(): array { return ['id' => 1]; }\nfunction load() { notFound(); }\n</Server>x"], 'E017', 'src/pages/u/[id].mor', 1],
            'TypeError of the site\'s own class' => [['src/app/TakesAnInt.php' => '<?php class TakesAnInt { public function __construct(int $n) {} }', 'src/components/C.mor' => "<Server>\nfunction load() {\nnew \\TakesAnInt([]);\n}\n</Server>\n<i></i>"] + $page('<C />'), 'E032', 'src/components/C.mor', 3],
            'broken stylesheet' => [$page("\n<link rel=\"stylesheet\" href=\"/gone.css\">"), 'E020', 'src/pages/index.mor', 5],
            'broken video poster' => [$page("\n<video poster=\"/gone.jpg\"></video>"), 'E020', 'src/pages/index.mor', 5],
            'hidden file' => [['public/.env' => 'x'] + $page("\n<a href=\"/.env\">x</a>"), 'E020', 'src/pages/index.mor', 5],
            'text for an int parameter' => [['src/pages/u/[id].mor' => '<Server>prop int $id; dynamic; static function sample(): array { return ["id" => 1]; } function head(Head $head): void { $head->title("T"); $head->description("D"); }</Server>x'] + $page("\n<a href=\"/u/abc\">x</a>"), 'E020', 'src/pages/index.mor', 5],
            'form to a page without submit()' => [$page("\n<form method=\"post\"></form>"), 'E020', 'src/pages/index.mor', 1],
            'dynamic route without sample()' => [['src/pages/u/[id].mor' => '<Server>prop int $id; dynamic;</Server>{$id}'], 'W001', 'src/pages/u/[id].mor', 1],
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
        $this->write(['src/layouts/main.mor' => '<html lang="en"><head></head><body><a href="/gone">x</a><slot /></body></html>', 'src/pages/two.mor' => self::HEAD]);
        $this->assertSame([['E020', 'src/layouts/main.mor', 1]], $this->check());
    }

    public function testStateSetInLoadIsFineAndNoindexNeedsNoDescription(): void
    {
        $this->write(['src/pages/index.mor' => "<Server>\nstate int \$n;\nfunction load() { \$this->n = 1; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->meta('robots', 'noindex'); }\n</Server>\n{\$n}"]);
        $this->assertSame([], $this->check());
    }
}
