<?php
namespace Mortise\Tests;

use Mortise\Compiler\Node\EachBlock;
use Mortise\Compiler\Node\Element;
use Mortise\Compiler\Node\Expr;
use Mortise\Compiler\Node\IfBlock;
use Mortise\Compiler\Node\Text;
use Mortise\Compiler\MarkupParser;
use Mortise\CompileError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkupParserTest extends TestCase
{
    private static function parse(string $markup): array
    {
        return MarkupParser::parse($markup, 'a.mortise');
    }

    public static function expressions(): array
    {
        return array_map(fn ($e) => [$e], [
            "'}'", '"}{"', '"{$a[\'b\']}"', 'match($a) { 1 => "x", default => "}" }',
            'array_map(function ($x) { return $x; }, $a)', 'fn($x) => $x', '$a > 1 ? "<b>" : "</p>"',
        ]);
    }

    #[DataProvider('expressions')]
    public function testFindsTheEndOfAnExpression(string $code): void
    {
        [$p] = self::parse("<p>{{$code}}</p>");
        $this->assertEquals([new Expr($code, false, 1)], $p->children);
    }

    public function testBuildsATree(): void
    {
        $nodes = self::parse(<<<'HTML'
        <!doctype html>
        <!-- {not parsed} <div> -->
        <Hero title="Hi {$name}!" wide count={1 + 2}>
          <br>
          <slot name="footer" />
          a < b &#123;
          {@html $body}
        </Hero>
        {#if $a > 1}x{:else if $b}y{:else}z{/if}
        {#each $items as $key => $item}<li>{$item}</li>{/each}
        HTML);

        $elements = array_values(array_filter($nodes, fn ($n) => !$n instanceof Text));
        [$hero, $if, $each] = $elements;

        $this->assertStringContainsString('<!doctype html>', $nodes[0]->text);
        $this->assertStringNotContainsString('not parsed', $nodes[0]->text . $nodes[1]->text);
        $this->assertSame(['Hero', 3], [$hero->tag, $hero->line]);
        $this->assertSame(['title', 'wide', 'count'], array_column($hero->attributes, 'name'));
        $this->assertEquals(['Hi ', new Expr('$name', false, 3), '!'], $hero->attributes[0]->value);
        $this->assertNull($hero->attributes[1]->value);
        $this->assertEquals(new Expr('1 + 2', false, 3), $hero->attributes[2]->value);
        $inner = array_values(array_filter($hero->children, fn ($n) => !$n instanceof Text));
        $this->assertSame(['br', 'slot'], [$inner[0]->tag, $inner[1]->tag]);
        $this->assertEquals(new Expr('$body', true, 7), $inner[2]);
        $this->assertStringContainsString('a &lt; b &#123;', implode('', array_map(fn ($n) => $n instanceof Text ? $n->text : '', $hero->children)));

        $this->assertInstanceOf(IfBlock::class, $if);
        $this->assertSame(['$a > 1', '$b', null], array_column($if->branches, 0));
        $this->assertInstanceOf(EachBlock::class, $each);
        $this->assertSame(['$items', '$key', '$item'], [$each->items, $each->key, $each->value]);
        $this->assertInstanceOf(Element::class, $each->children[0]);
    }

    public static function invalid(): array
    {
        return [
            'comment hides brace' => ["<p>\n{\$a // }</p>", 'E006', 2],
            'closes our parenthesis' => ['{$a); f(1}', 'E006', 1],
            'statement' => ['{$a; $b}', 'E006', 1],
            'unclosed expression' => ["\n\n{\$a", 'E006', 3],
            'empty' => ['<p>{ }</p>', 'E006', 1],
            'superglobal' => ['{$_GET["q"]}', 'E004', 1],
            'superglobal in each' => ['{#each $_POST as $v}{/each}', 'E004', 1],
            'bad loop variable' => ['{#each $a as $this}{/each}', 'E007', 1],
            'mismatched tags' => ["<div>\n<p></div>", 'E007', 2],
            'unclosed tag' => ['<div>', 'E007', 1],
            'stray closing tag' => ['</div>', 'E007', 1],
            'block crosses tag' => ['{#if $a}<p>{/if}</p>', 'E007', 1],
            'unclosed block' => ['{#if $a}', 'E007', 1],
            'stray else' => ['{:else}', 'E007', 1],
            'unquoted value' => ['<a href={$a} id=x>', 'E007', 1],
            'expression as name' => ['<a {$a}="1"></a>', 'E007', 1],
            'expression as tag' => ['<{$a}></a>', 'E007', 1],
            'block in attribute' => ['<a class="{#if $a}x{/if}"></a>', 'E007', 1],
            'inline script' => ['<script>let a = 1;</script>', 'E007', 1],
            'indented style' => ['<div><style>a{}</style></div>', 'E007', 1],
            'unclosed comment' => ['<!-- {$a}', 'E007', 1],
        ];
    }

    #[DataProvider('invalid')]
    public function testRejects(string $markup, string $code, int $line): void
    {
        try {
            self::parse($markup);
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame([$code, $line], [$e->diagnostic->code, $e->diagnostic->line], $e->getMessage());
        }
    }
}
