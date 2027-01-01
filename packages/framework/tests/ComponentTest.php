<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Runtime\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComponentTest extends TestCase
{
    private const LAYOUT = <<<'M'
    <Server>
      prop string $nav = 'light';
      function head(Head $head) { $head->title('Layout'); $head->description('From layout'); }
    </Server>
    <html><head><meta charset="utf-8"></head><body class={$nav}><slot /></body></html>
    M;

    private static int $run = 0;
    public static string $trace = '';

    /**
     * Compiles the components, a page and a layout, then renders the page.
     * @param array<string, string> $components name => source
     */
    private static function render(string $page, array $components = [], array $props = [], string $layout = self::LAYOUT): string
    {
        $map = new ComponentMap('T' . ++self::$run . '_');
        foreach ($components as $name => $source) {
            $map->add($name, "$name.mor", $source);
        }
        $compiler = new Compiler($map);
        $dir = sys_get_temp_dir() . '/mortise-test-' . getmypid();
        @mkdir($dir);

        $classes = [];
        $sources = ['Page' => $page, 'Layout' => $layout];
        foreach ($components as $name => $source) {
            $sources[$map->className($name)] = $source;
        }
        foreach ($sources as $key => $source) {
            $class = str_starts_with($key, 'T') ? $key : 'T' . self::$run . "_$key";
            $code = $compiler->compile($source, "$key.mor", $class, $key === 'Page');
            file_put_contents("$dir/$class.php", $code);
            require "$dir/$class.php";
            unlink("$dir/$class.php");
            $classes[$key] = $class;
        }

        return (new Renderer())->page($classes['Page'], $classes['Layout'], $props);
    }

    private const CARD = <<<'M'
    <Server>
      prop string $title;
      prop int $count = 1 + 1;
      prop bool $wide = false;
      state string $upper;
      function load() { $this->upper = strtoupper($this->title); }
      function head(Head $head) {
          $head->title('Card');
          $head->jsonLd(['name' => $this->title]);
      }
    </Server>
    <div class={$wide}><h2>{$upper} {$count}</h2><slot>empty</slot><footer><slot name="footer" /></footer></div>
    M;

    public function testPropsStateSlotsAndScope(): void
    {
        $out = self::render(
            <<<'M'
            <Server>
              prop array $items;
              state string $who = 'ann';
            </Server>
            {#each $items as $item}<Card title="a &amp; {$item}" count={3}><b>{$who}:{$item}</b><template slot="footer">{$item}!</template></Card>{/each}
            <Card title="x" wide />
            M,
            ['Card' => self::CARD],
            ['items' => ['<i>']]
        );

        $this->assertStringContainsString('<h2>A &amp; &lt;I&gt; 3</h2><b>ann:&lt;i&gt;</b><footer>&lt;i&gt;!</footer>', $out);
        $this->assertStringContainsString('<div class><h2>X 2</h2>empty<footer></footer></div>', $out);
    }

    public function testHeadIsMergedByRankAndJsonLdCannotCloseTheScript(): void
    {
        $out = self::render(
            <<<'M'
            <Server>
              function head(Head $head) {
                  $head->title('Page <1>');
                  $head->canonical('javascript:alert(1)');
                  $head->meta('og:type', 'website');
              }
              function layoutProps(): array { return ['nav' => 'dark']; }
            </Server>
            <Card title="</script><script>" />
            M,
            ['Card' => self::CARD]
        );

        $head = substr($out, 0, strpos($out, '</head>'));
        $this->assertStringContainsString('<title>Page &lt;1&gt;</title>', $head);
        $this->assertSame(1, substr_count($head, '<title>'));
        $this->assertStringContainsString('<meta name="description" content="From layout">', $head);
        $this->assertStringContainsString('<meta property="og:type" content="website">', $head);
        $this->assertStringContainsString('<link rel="canonical" href="#">', $head);
        $this->assertStringContainsString('<script type="application/ld+json">', $head);
        $this->assertSame(1, substr_count($head, '</script>'));
        $this->assertStringContainsString('<body class="dark">', $out);
    }

    public function testLoadRunsBeforeHeadAndParentBeforeChild(): void
    {
        $trace = fn (string $name) => "<Server>\n function load() { \\" . self::class . "::\$trace .= '$name.load '; }\n"
            . " function head(Head \$head) { \\" . self::class . "::\$trace .= '$name.head '; }\n</Server>\n";
        self::$trace = '';
        self::render($trace('page') . '<Child />', ['Child' => $trace('child') . 'c']);
        $this->assertSame('page.load page.head child.load child.head ', self::$trace);
    }

    public static function invalid(): array
    {
        return [
            'slot template inside a block' => ['<Card title="a">{#if true}<template slot="footer">F</template>{/if}</Card>', 'E007'],
            'misspelled slot' => ['<Card title="a"><template slot="fotter">F</template></Card>', 'E012'],
            'content with no slot for it' => ['<Bare>lost</Bare>', 'E012'],
            'own name used outside its closure' => ['{implode(array_map(fn ($zz) => $zz, [1])) . $zz}', 'E013'],
            'read before assignment' => ['{$zz . ($zz = 1)}', 'E013'],
            'closure cannot see outer scope' => ['<Server>state int $n = 1;</Server>{(function () { return $n; })()}', 'E013'],
            'unusable type' => ['<Server>prop callable $f;</Server>', 'E003'],
            'void type' => ['<Server>state void $f;</Server>', 'E003'],
            'nullable union' => ['<Server>state ?string|int $f;</Server>', 'E003'],
            'nullable mixed' => ['<Server>state ?mixed $f;</Server>', 'E003'],
            'repeated type' => ['<Server>state int|INT $f;</Server>', 'E003'],
            'unknown component' => ['<Nope />', 'E011'],
            'unknown prop' => ['<Card title="a" colour="red" />', 'E012'],
            'missing prop' => ['<Card />', 'E012'],
            'quoted value for int' => ['<Card title="a" count="3" />', 'E012'],
            'bare value for string' => ['<Card title />', 'E012'],
            'misspelled variable' => ['{#if false}{$titel}{/if}', 'E013'],
            'loop variable after loop' => ['{#each [1] as $n}{/each}{$n}', 'E013'],
            'loop variable hides another' => ['{#each [1] as $n}{#each [2] as $n}{/each}{/each}', 'E005'],
            'template outside component' => ['<template slot="a"></template>{$x}', 'E013'],
        ];
    }

    #[DataProvider('invalid')]
    public function testCompileErrors(string $page, string $code): void
    {
        try {
            self::render($page, ['Card' => self::CARD, 'Bare' => '<hr>']);
            $this->fail('compiled');
        } catch (CompileError $e) {
            $this->assertSame($code, $e->diagnostic->code, $e->getMessage());
        }
    }

    public function testClosureParametersAreNotUnknownVariables(): void
    {
        $out = self::render('{implode(",", array_map(fn ($n) => $n * 2, [1, 2]))}{implode(array_map(function (int $m) { $d = $m; return $d; }, [3]))}');
        $this->assertStringContainsString('2,43', $out);
    }

    public function testVariablesOwnedByAnExpressionAreNotUnknown(): void
    {
        $out = self::render(<<<'M'
        <Server>state array $pairs = [[1, 2]]; prop String $s = 'a'; static function x() {}</Server>
        {(function ($p) { [$a, $b] = $p[0]; foreach ($p as $k => $v) { $a += $k; } return $a . $b; })($pairs)}
        {(function () use ($pairs) { return count($pairs); })()}
        {implode(array_map(fn ($n) => $n . $s, [7]))}
        {\DateTimeImmutable::class}{static::x()}
        M);
        $this->assertStringContainsString('12', $out);
        $this->assertStringContainsString('7a', $out);
        $this->assertSame([], \Mortise\Compiler\Php::unknownVariables('Foo::$bar', []));
    }

    public function testLaterHeadCallWinsAndCanonicalIsSingle(): void
    {
        $out = self::render(<<<'M'
        <Server>function head(Head $head) {
            $head->title('generic'); $head->title('specific');
            $head->canonical('/a'); $head->link('Canonical', '/b');
            $head->meta('article:author', 'x');
        }</Server>
        M);
        $this->assertStringContainsString('<title>specific</title>', $out);
        $this->assertSame(1, substr_count(strtolower($out), 'canonical'));
        $this->assertStringContainsString('href="/b"', $out);
        $this->assertStringContainsString('<meta property="article:author"', $out);
    }

    public function testHeadLinksCannotLoadForeignCodeAndBadBytesDoNotBreakJsonLd(): void
    {
        foreach (['https://e.com/a.css', '//e.com/a.css', '/\\e.com/a.css'] as $url) {
            try {
                self::render('<Server>prop string $u; function head(Head $head) { $head->link("Stylesheet", $this->u); }</Server>', [], ['u' => $url]);
                $this->fail($url);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $out = self::render(<<<'M'
        <Server>function head(Head $head) { $head->link('preload', '/a.css'); $head->jsonLd(['a' => "\xff"]); }</Server>
        M);
        $this->assertStringContainsString('<link rel="preload" href="/a.css">', $out);
        $this->assertStringContainsString('ld+json', $out);
    }

    public function testOnlyUsedCssIsSentAndItStaysInItsComponent(): void
    {
        $out = self::render(
            "<style> h1 { a: page } </style>\n<h1>t</h1><Box><em>slotted</em></Box><Box />",
            ['Box' => '<style> div, em { b: box } </style><div><slot /></div>', 'Unused' => '<style> p { c: no } </style><p></p>'],
            layout: "<style> body { d: layout } </style>\n<html><head></head><body><slot /></body></html>",
        );

        preg_match('~<style>(.*)</style></head>~s', $out, $style);
        preg_match_all('~\[(data-s-\w+)\]~', $style[1], $marks);
        [$layout, $box, , $page] = $marks[1];
        // Layout first, then components, then the page, so the later one wins a tie.
        $this->assertSame("body[$layout]{d: layout}div[$box],em[$box]{b: box}h1[$page]{a: page}", $style[1]);
        $this->assertStringContainsString("<body $layout><h1 $page>t</h1><div $box><em $page>slotted</em></div><div $box></div></body>", $out);
        $this->assertStringNotContainsString('head data-s', $out);
    }

    public function testRuntimeErrorsPointAtTheSourceLine(): void
    {
        try {
            self::render("<Server>\n  function load() {}\n</Server>\n<p>\n{intdiv(1, 0)}</p>");
            $this->fail('rendered');
        } catch (\DivisionByZeroError $e) {
            $this->assertSame(5, $e->getLine());
        }
    }

    public function testNamesMustBeUniqueIgnoringCase(): void
    {
        $map = new ComponentMap();
        $map->add('Hero', 'Hero.mor', 'x');
        $this->expectException(CompileError::class);
        $map->add('HERO', 'form/HERO.mor', 'x');
    }
}
