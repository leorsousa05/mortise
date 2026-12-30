<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Emitter;
use Mortise\Compiler\MarkupParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmitterTest extends TestCase
{
    private static function compile(string $markup): string
    {
        return Emitter::emit(MarkupParser::parse($markup, 'a.mortise'), 'a.mortise');
    }

    private static function render(string $markup, array $vars = []): string
    {
        $code = self::compile($markup);
        ob_start();
        try {
            (static function (string $__code, array $__vars): void {
                extract($__vars);
                eval('?>' . $__code);
            })($code, $vars);
        } finally {
            $out = ob_get_clean();
        }

        return $out;
    }

    private const ATTACK = '"\'><script>alert(1)</script>';

    public function testTextAndAttributesAreEscaped(): void
    {
        $out = self::render('<p title={$x} class="a {$x}">{$x}</p>', ['x' => self::ATTACK]);
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertSame(3, substr_count($out, '&lt;script&gt;'), $out);
        $this->assertSame(4, substr_count($out, '"'), $out);
    }

    public static function urls(): array
    {
        return [
            'script' => ['<a href={$u}>x</a>', 'javascript:alert(1)', '<a href="#">x</a>'],
            'case and whitespace' => ['<a href={$u}>x</a>', " Java\tScr\nipt:alert(1)", '<a href="#">x</a>'],
            'control byte' => ['<a href={$u}>x</a>', "\x01javascript:alert(1)", '<a href="#">x</a>'],
            'data' => ['<iframe src={$u}></iframe>', 'data:text/html,x', '<iframe src="#"></iframe>'],
            'split scheme' => ['<a href="java{$u}">x</a>', 'script:alert(1)', '<a href="#">x</a>'],
            'entity in literal' => ['<a href="javascript&colon;{$u}">x</a>', 'alert(1)', '<a href="#">x</a>'],
            'form action' => ['<form action={$u}></form>', 'vbscript:x', '<form action="#"></form>'],
            'object data' => ['<object data={$u}></object>', 'javascript:x', '<object data="#"></object>'],
            'upper case name' => ['<a HREF={$u}>x</a>', 'javascript:x', '<a HREF="#">x</a>'],
            'https' => ['<a href={$u}>x</a>', 'https://e.com/?a=1&b=2', '<a href="https://e.com/?a=1&amp;b=2">x</a>'],
            'protocol relative' => ['<a href={$u}>x</a>', '//e.com', '<a href="//e.com">x</a>'],
            'relative with colon' => ['<a href="/a/{$u}">x</a>', 'b:c', '<a href="/a/b:c">x</a>'],
            'mail' => ['<a href="mailto:{$u}">x</a>', 'a@b.co', '<a href="mailto:a@b.co">x</a>'],
        ];
    }

    #[DataProvider('urls')]
    public function testUrlAttributes(string $markup, string $url, string $expected): void
    {
        $this->assertSame($expected, self::render($markup, ['u' => $url]));
    }

    public function testDynamicCanonicalLinkIsAllowed(): void
    {
        $this->assertSame('<link rel="canonical" href="/a">', self::render('<link rel="canonical" href={$u}>', ['u' => '/a']));
    }

    public function testUrlIsStringifiedOnce(): void
    {
        $sneaky = new class implements \Stringable {
            private int $calls = 0;
            public function __toString(): string
            {
                return $this->calls++ ? 'javascript:alert(1)' : '/ok';
            }
        };
        $this->assertSame('<a href="/ok"></a>', self::render('<a href={$u}></a>', ['u' => $sneaky]));
    }

    public function testBooleanAndNullAttributes(): void
    {
        $this->assertSame(
            '<input required aria-hidden="true" value="0">',
            self::render('<input required={true} disabled={false} title={null} aria-hidden={true} value={0}>')
        );
    }

    public function testControlFlowRawAndTags(): void
    {
        $out = self::render(
            '<ul>{#each $items as $k => $v}<li>{$k}:{$v}</li>{/each}</ul>{#if $a and $b}y{:else if $a}e{:else}n{/if}{@html $raw}<div /><br>',
            ['items' => ['x' => 1], 'a' => true, 'b' => false, 'raw' => '<b>ok</b>']
        );
        $this->assertSame('<ul><li>x:1</li></ul>e<b>ok</b><div></div><br>', $out);
    }

    public function testLiteralTextCannotRunAsPhpAndLinesStayAligned(): void
    {
        $code = self::compile("<p>it's \\ \$x</p>\n\n<p>\n{\$y}</p>");
        $this->assertSame("<p>it's \\ \$x</p>\n\n<p>\n1</p>", self::render("<p>it's \\ \$x</p>\n\n<p>\n{\$y}</p>", ['y' => 1]));
        $line = array_key_first(array_filter(explode("\n", $code), fn ($l) => str_contains($l, '$y')));
        $this->assertSame(3, $line, $code);
    }

    public function testNonStringValuesAreRefused(): void
    {
        foreach ([true, ['a']] as $value) {
            try {
                self::render('{$x}', ['x' => $value]);
                $this->fail('printed');
            } catch (\TypeError $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public static function forbidden(): array
    {
        return array_map(fn ($c) => [$c[0], $c[1] ?? 'E008'], [
            ['<a onclick={$x}></a>'], ['<a ONCLICK="f({$x})"></a>'], ['<p style={$x}></p>'],
            ['<iframe srcdoc={$x}></iframe>'], ['<img srcset={$x}>'], ['<link imagesrcset={$x}>'],
            ['<script src={$x}></script>'], ['<meta http-equiv="refresh" content={$x}>'],
            ['<meta HTTP-EQUIV={$x} content="1">'], ['<svg><animate values={$x} /></svg>'],
            ['<svg><set to="{$x}" /></svg>'],
            ['<svg><script href={$x}></script></svg>'], ['<svg><script xlink:href={$x}></script></svg>'],
            ['<base href={$x}>'], ['<link rel="stylesheet" href={$x}>'], ['<link rel="Preload" href="/a/{$x}">'],
            ['<link rel="modulepreload" href={$x}>'], ['<link rel={$r} href={$x}>'],
            ['{print $x}', 'E006'], ['{exit($x)}', 'E006'], ['{#each [1] as $1}{/each}', 'E007'],
            ['<a href="javascript:void(0)"></a>', 'E009'],
            ['<a href="&#106;avascript:x"></a>', 'E009'],
            ['<a href="/" HREF={$x}></a>', 'E010'], ['<a `$x`="1"></a>', 'E010'],
        ]);
    }

    #[DataProvider('forbidden')]
    public function testRejects(string $markup, string $code): void
    {
        try {
            self::compile($markup);
            $this->fail('compiled');
        } catch (CompileError $e) {
            $this->assertSame($code, $e->diagnostic->code, $e->getMessage());
        }
    }
}
