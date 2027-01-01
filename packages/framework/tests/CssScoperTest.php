<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\CssScoper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CssScoperTest extends TestCase
{
    public static function css(): array
    {
        return [
            'each selector, last part' => ['.a h1, .b > p { c: d }', '.a h1[s],.b > p[s]{c: d}'],
            'pseudo class' => ['a:hover { c: d }', 'a:hover[s]{c: d}'],
            'pseudo element' => ['.a::before, p:after, li ::marker { c: d }', '.a[s]::before,p[s]:after,li [s]::marker{c: d}'],
            'commas inside functions' => [':is(a, b) p:not(.x, .y) { c: d }', ':is(a, b) p:not(.x, .y)[s]{c: d}'],
            'strings' => ['a[title="x,{::y}"] { content: "};{" }', 'a[title="x,{::y}"][s]{content: "};{"}'],
            'escaped colon' => ['.sm\:\:x { c: d }', '.sm\:\:x[s]{c: d}'],
            'comments' => ["/* a { } */ p /* , q */ { c: d /* } */ }", 'p[s]{c: d}'],
            'url with comment marks and semicolon' => ['p { b: url(data:x;/*y*/) }', 'p[s]{b: url(data:x;/*y*/)}'],
            'nesting' => ['.a { c: d; &:hover { e: f } .b { g: h } }', '.a[s]{c: d;&:hover[s]{e: f}.b[s]{g: h}}'],
            'media and supports' => ['@media (width > 1px) { p { c: d } }', '@media (width > 1px){p[s]{c: d}}'],
            'container and layer' => ['@layer x, y; @layer x { @container (a) { p { c: d } } }', '@layer x, y;@layer x{@container (a){p[s]{c: d}}}'],
            'keyframes are left alone' => ['@keyframes k { from { o: 0 } 50% { o: 1 } }', '@keyframes k{from { o: 0 } 50% { o: 1 }}'],
            'font face is left alone' => ['@font-face { font-family: x }', '@font-face{font-family: x}'],
            'comment inside a selector' => ['.a/**/:hover { c: d } h1 b/**/i { c: d }', '.a:hover[s]{c: d}h1 b i[s]{c: d}'],
            'escaped quote outside a string' => [".it\\'s { c: d } /* don't { */", ".it\\'s[s]{c: d}"],
            'line continuation in a string' => ["p { content: \"a\\\nb\" }", 'p[s]{content: "ab"}'],
            'escaped trailing space' => ['.a\\  { c: d }', '.a\\ [s]{c: d}'],
            'last statement gets its semicolon' => ['p { c: d } @layer x', 'p[s]{c: d}@layer x;'],
            'custom property block' => ['p { --x: { a: b }; }', 'p[s]{--x:{ a: b };}'],
        ];
    }

    #[DataProvider('css')]
    public function testScopes(string $css, string $expected): void
    {
        $this->assertSame($expected, CssScoper::scope($css, 's', 'a.mor', 1));
    }

    public static function invalid(): array
    {
        return array_map(fn ($css) => [$css], [
            'p { c: "</style><script>" }', '/* </STYLE> */', 'p { c: d', 'p { } }', 'p { c: "x }', 'p { c: f( }',
            '@import "a.css";', '@charset "utf-8";',
            'p{a:b} <', '/style><img src=x>', 'a{--x:<//**/style>}', 'p{a:b}\\', 'junk; p{a:b}', 'p{x:)(}', 'p)({x:y}', 'a,{x:y}',
            str_repeat('a{', 40) . str_repeat('}', 40),
        ]);
    }

    #[DataProvider('invalid')]
    public function testRejects(string $css): void
    {
        try {
            CssScoper::scope($css, 's', 'a.mor', 7);
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame(['E014', 7], [$e->diagnostic->code, $e->diagnostic->line]);
        }
    }
}
