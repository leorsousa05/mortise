<?php
namespace Mortise\Tests;

use Mortise\Build\BasePath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BasePathTest extends TestCase
{
    public static function addresses(): array
    {
        return [
            ['<a href="/">x</a>', '<a href="/m/">x</a>'],
            ['<a href="/a?q=1#t">x</a>', '<a href="/m/a?q=1#t">x</a>'],
            ["<img alt='' src='/a.png'>", "<img alt='' src='/m/a.png'>"],
            ['<img srcset="/a.webp 480w, /b.webp 960w" sizes="100vw">', '<img srcset="/m/a.webp 480w, /m/b.webp 960w" sizes="100vw">'],
            ['<form action="/s"><button formaction="/t">', '<form action="/m/s"><button formaction="/m/t">'],
            ['<div data-island="/_mortise/a-1.js">', '<div data-island="/m/_mortise/a-1.js">'],
            ['<script type="module" src="/r.js"></script>', '<script type="module" src="/m/r.js"></script>'],
            ['<p style="background:url(&quot;/a.png&quot;)">', '<p style="background:url(&quot;/m/a.png&quot;)">'],
            ['<style>a{background:url(/a.png)}b{background:url("/b.png")}</style>', '<style>a{background:url(/m/a.png)}b{background:url("/m/b.png")}</style>'],
            ['<a data-x="1>2" href="/y">', '<a data-x="1>2" href="/m/y">'],
            ['<a title="x"href="/y">', '<a title="x"href="/m/y">'],
            ['<img srcset="/a.png 1x ,/b.png 2x">', '<img srcset="/m/a.png 1x ,/m/b.png 2x">'],
        ];
    }

    #[DataProvider('addresses')]
    public function testPrefixesEveryAddress(string $html, string $expected): void
    {
        $this->assertSame($expected, BasePath::add($html, '/m'));
    }

    public static function others(): array
    {
        return array_map(fn (string $html) => [$html], [
            '<a href="//cdn.test/x"><a href="https://a.test/"><a href="#a"><a href="about"><a href="mailto:a@b.test">',
            '<pre>&lt;a href="/about"&gt;</pre> href="/text" url(/text)',
            '<a title="href=&quot;/x&quot;" data-props="{&quot;href&quot;:&quot;/x&quot;}">',
            '<textarea><a href="/x"></textarea><!-- <a href="/x"> --><title>url(/x)</title>',
            '<script type="application/ld+json">{"a":"<a href=\"/x\">"}</script>',
            '<style>a::after{content:"url(/x)"}/* url(/x) */b{background:url(//cdn.test/x)}</style>',
        ]);
    }

    #[DataProvider('others')]
    public function testLeavesEverythingElseAlone(string $html): void
    {
        $this->assertSame($html, BasePath::add($html, '/m'));
    }

    public function testALargeElementIsNoProblem(): void
    {
        $long = str_repeat('a-b*c<d ', 400000);
        $html = "<script>$long</script><!--$long--><style>/*$long*/a{content:\"$long\"}b{background:url(data:x,$long)}</style><a href=\"/y\">";
        $this->assertSame(str_replace('"/y"', '"/m/y"', $html), BasePath::add($html, '/m'));
    }

    public function testNoBaseNoChange(): void
    {
        $this->assertSame('<a href="/">', BasePath::add('<a href="/">', ''));
    }
}
