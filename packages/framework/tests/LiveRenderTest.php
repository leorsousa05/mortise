<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiveRenderTest extends TestCase
{
    private static int $next = 0;

    private static function render(string $source, array $props = []): string
    {
        $class = 'LiveRender' . ++self::$next;
        $code = (new Compiler(new ComponentMap()))->compile($source, 'components/A.mor', $class);
        $file = tempnam(sys_get_temp_dir(), 'live');
        file_put_contents($file, $code);
        require $file;
        unlink($file);
        ob_start();
        (new $class($props))->__render();

        return ob_get_clean();
    }

    private const COUNTER = "<Live>\n  state count = 0;\n  computed double = count * 2;\n</Live>\n\n<div><button on:click={count += 1}>Add</button> <b>{count}</b> {double}</div>\n";

    public function testRendersTheFirstViewWithMarks(): void
    {
        $html = self::render(self::COUNTER);

        $this->assertStringContainsString('<button data-m="1">Add</button>', $html);
        $this->assertStringContainsString('<b><!--m:2-->0<!--/m--></b>', $html);
        $this->assertStringContainsString('data-island="/_mortise/a-', $html);
        $this->assertStringContainsString('data-when="visible"', $html);

        $module = Compiler::island(self::COUNTER, 'components/A.mor')['code'];
        $this->assertStringContainsString('export function mount(el, context)', $module);
    }

    public function testPrivateFieldsNeverReachThePage(): void
    {
        $html = self::render(
            "<Server>\n  prop array \$items;\n</Server>\n<Live>\n  fromServer items: [{id: number, name: text}];\n</Live>\n<ul>{#each items as i (i.id)}<li>{i.name}</li>{/each}</ul>\n",
            ['items' => [['id' => 1, 'name' => 'Pen', 'cost' => 77123, 'email' => 'a@b.test']]],
        );

        $this->assertStringContainsString('<!--e:1--><li><!--m:2-->Pen<!--/m--></li><!--/e-->', $html);
        $this->assertStringNotContainsString('77123', $html);
        $this->assertStringNotContainsString('a@b.test', $html);
    }

    public function testHostileTextStaysText(): void
    {
        $html = self::render(
            "<Server>\n  prop string \$s;\n  prop string \$url;\n</Server>\n<Live>\n  fromServer s: text, url: text;\n</Live>\n<p><a href={url} title={s}>{s}</a></p>\n",
            ['s' => '</p><img src=x onerror=alert(1)>', 'url' => "java\nscript:alert(1)"],
        );

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('href="#"', $html);
    }

    public function testAttributesFollowBooleansAndForms(): void
    {
        $html = self::render(
            "<Live>\n  state q = 'a\"b';\n  state size = 'm';\n  state off = false;\n</Live>\n<div hidden={off} class=\"x {q}\">\n<input bind:value={q}><textarea bind:value={q}></textarea>\n"
            . "<select bind:value={size}><option value=\"s\">S</option><option value=\"m\">M</option></select><button disabled={!off}>b</button></div>\n"
        );

        $this->assertStringContainsString('class="x a&quot;b"', $html);
        $this->assertStringContainsString('<input value="a&quot;b" data-m="', $html);
        $this->assertStringContainsString('>a&quot;b</textarea>', $html);
        $this->assertStringContainsString('<option value="m" selected>', $html);
        $this->assertStringContainsString(' disabled', $html);
        $this->assertStringNotContainsString(' hidden', $html);
    }

    public function testTextOfATextareaMarksTheElement(): void
    {
        $html = self::render("<Live>\n  state n = 1;\n</Live>\n<div><textarea>n is {n}</textarea></div>\n");

        $this->assertStringContainsString('<textarea data-m="1">n is 1</textarea>', $html);
    }

    public function testIfRendersTheBranchThatIsTrue(): void
    {
        $html = self::render("<Live>\n  state n = 1;\n</Live>\n<div>{#if n > 1}<b>many</b>{:else if n == 1}\n  <i>{n} only</i>\n{:else}<u>none</u>{/if}{#if n == 0}<s>zero</s>{/if}</div>\n");

        $this->assertStringContainsString('<!--i:1:1--><i><!--m:2-->1<!--/m--> only</i><!--/i-->', $html);
        $this->assertStringContainsString('<!--i:3:-1--><!--/i-->', $html);
        $this->assertStringNotContainsString('many', $html);
    }

    public function testACheckboxIsBoundBothWays(): void
    {
        $html = self::render("<Live>\n  state ok = true;\n  state no = false;\n</Live>\n<div><input type=\"checkbox\" bind:checked={ok}><input type=\"checkbox\" bind:checked={no}></div>\n");

        $this->assertStringContainsString('<input type="checkbox" checked data-m="1">', $html);
        $this->assertStringContainsString('<input type="checkbox" data-m="2">', $html);
    }

    public static function mistakes(): array
    {
        $live = "<Live>\n  state n = 0;\n  state list = [1];\n</Live>\n";

        return [
            [$live . '<p>{@html n}</p>', '{@html}'],
            [$live . '<p onclick={n}>x</p>', 'on:click'],
            [$live . '<p on:click="n">x</p>', 'on:click={'],
            [$live . '<p>{$n}</p>', 'write n'],
            [$live . '<p>{list}</p>', 'cannot be printed'],
            [$live . '<p>{nope}</p>', "no 'nope'"],
            [$live . '<p style={n}>x</p>', 'style'],
            [$live . '<div>{#if n}<p>x</p>{/if}</div>', 'true or false'],
            [$live . '<div>{#if n > 0}<p>x</p><p>y</p>{/if}</div>', 'one element'],
            [$live . '<div>{#if n > 0}x{/if}</div>', 'one element'],
            [$live . '<table>{#if n > 0}<tr><td>x</td></tr>{/if}</table>', '<tbody>'],
            [$live . '<ul>{#each list as i}<li>{i}</li>{/each}</ul>', '(item.id)'],
            [$live . '<ul>{#each list as i (i)}x{/each}</ul>', 'one element'],
            [$live . '<ul>{#each list as i (i > 0)}<li>x</li>{/each}</ul>', 'a number or a text'],
            [$live . '<table>{#each list as i (i)}<tr><td>{i}</td></tr>{/each}</table>', '<tbody>'],
            [$live . '<div><Card /></div>', '<Card>'],
            [$live . '<div><slot /></div>', '<slot>'],
            [$live . '<p bind:value={n}>x</p>', 'bind:value'],
            [$live . '<input bind:checked={n}>', 'bind:checked'],
            [$live . '<input type="checkbox" bind:checked={n}>', 'true or false'],
            [$live . '<button on:keydown.nope={n = 1}>x</button>', '.nope'],
            [$live . '<p>a</p><p>b</p>', 'one HTML element'],
            [$live . "<p>a</p>\n<Client>\nexport function mount() {}\n</Client>\n", 'not both'],
            ["<Live>\n  fromServer nope: text;\n</Live>\n<p>x</p>\n", 'prop'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakesSayWhatToWrite(string $source, string $advice): void
    {
        try {
            self::render($source);
            $this->fail('Compiled without a word');
        } catch (CompileError $e) {
            $this->assertStringContainsString($advice, $e->getMessage());
        }
    }
}
