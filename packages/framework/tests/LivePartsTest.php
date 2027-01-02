<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Runtime\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What PHP prints once inside a live component: <Image>, plain components, slots and islands. */
final class LivePartsTest extends TestCase
{
    private static int $next = 0;

    private const TAG = "<Server>\n  prop string \$text;\n  prop int \$n = 1;\n</Server>\n<b class=\"tag\">{\$text}:{\$n}</b>\n";
    private const MAP = "<div></div>\n<Client>\n  export function mount(el) {}\n</Client>\n";

    private static function live(string $markup, string $more = ''): string
    {
        return "<Server>\n  prop array \$list = [];\n</Server>\n<Live>\n  fromServer list: [{id: number, name: text, src: text, qty: number}];\n  state n = 1;\n  state q = '';\n  computed twice = n * 2;\n  $more\n</Live>\n<div>$markup</div>\n";
    }

    /** @return array{ComponentMap, string} the classes of each, loaded */
    private static function compile(array $sources): array
    {
        $map = new ComponentMap('Parts' . ++self::$next . '_');
        foreach ($sources as $name => $source) {
            $map->add($name, "src/components/$name.mor", $source);
        }
        foreach ($sources as $name => $source) {
            $file = tempnam(sys_get_temp_dir(), 'live');
            file_put_contents($file, (new Compiler($map))->compile($source, "src/components/$name.mor", $map->className($name)));
            require $file;
            unlink($file);
        }

        return [$map, $map->className('Box')];
    }

    private static function render(string $box, array $list = [], array $slots = []): string
    {
        [, $class] = self::compile(['Tag' => self::TAG, 'Chart' => self::MAP, 'Box' => $box]);

        return (new Renderer(null))->component($class, $list ? ['list' => $list] : [], $slots);
    }

    public function testEachIsPrintedByPhp(): void
    {
        $html = self::render(self::live(
            '<Image src="/a.jpg" alt="A" /><Tag text="fixed" n={3} /><Chart client="load" /><p><slot /></p>'
            . '<ul>{#each list.filter(r => r.qty > 0) as r (r.id)}<li hidden={q != \'\'}><Image src={r.src} alt={r.name} /><Tag text="row {r.name}" n={r.qty} /></li>{/each}</ul>',
        ), [['id' => 1, 'name' => 'Pen', 'src' => '/pen.jpg', 'qty' => 2]], ['default' => function () { echo '<em data-m="1">said</em>'; }]);

        $this->assertStringContainsString('src="/a.jpg" alt="A"', $html);
        $this->assertMatchesRegularExpression('~<!--s--><b class="tag">fixed:3</b>\s*<!--/s-->~', $html);
        $this->assertStringContainsString('src="/pen.jpg" alt="Pen"', $html);
        $this->assertStringContainsString('row Pen:2', $html);
        $this->assertStringContainsString('<!--s--><em data-m="1">said</em><!--/s-->', $html);
        $this->assertMatchesRegularExpression('~<!--s--><div data-island="[^"]*chart~', $html);
    }

    public function testRowsWhoseKeysLookAlikeKeepTheirOwnContent(): void
    {
        $box = "<Server>\n  prop array \$list = [];\n</Server>\n<Live>\n  fromServer list: [{name: text, inner: [{name: text, value: text}]}];\n</Live>\n"
            . "<div>{#each list as a (a.name)}<ul>{#each a.inner as b (b.name)}<li><Tag text={b.value} /></li>{/each}</ul>{/each}</div>\n";
        [, $class] = self::compile(['Tag' => self::TAG, 'Box' => $box]);

        $html = (new Renderer(null))->component($class, ['list' => [
            ['name' => 'a b', 'inner' => [['name' => 'c', 'value' => 'first']]],
            ['name' => 'a', 'inner' => [['name' => 'b c', 'value' => 'second']]],
        ]], []);

        $this->assertStringContainsString('second:1', $html);
    }

    public static function mistakes(): array
    {
        $changing = static fn (string $tag) => "<ul>{#each list.filter(r => r.name != q) as r (r.id)}<li>$tag</li>{/each}</ul>";

        return [
            'image in a changing list' => [$changing('<Image src={r.src} alt="x" />'), "follows 'q'"],
            'component behind a changing if' => ['{#if n > 1}<p><Tag text="a" /></p>{/if}', "follows 'n'"],
            'island in a changing list' => [$changing('<Chart client="load" />'), "follows 'q'"],
            'slot in a changing if' => ['{#if n > 1}<p><slot /></p>{/if}', "follows 'n'"],
            'a value that changes' => ['<Tag text="a" n={n} />', "cannot follow 'n'"],
            'through computed' => ['<Tag text="a" n={twice} />', "cannot follow 'twice'"],
            'a field that an event changes' => ['<ul>{#each list as r (r.id)}<li><Tag text="a" n={r.qty} /> <button on:click={r.qty += 1}>+</button></li>{/each}</ul>', "'qty' of a row changes"],
            'a field deeper in a value passed whole' => ['<ul>{#each deep as r (r.id)}<li><Tag text="a" n={r} />{#each r.lines as l (l.id)}<button on:click={l.qty += 1}>+</button>{/each}</li>{/each}</ul>', "'qty' of a row changes"],
            'a field of a record inside a value' => ['<ul>{#each list as r (r.id)}<li><Tag text="a" n={{row: r}} /> <button on:click={r.qty += 1}>+</button></li>{/each}</ul>', "'qty' of a row changes"],
            'alone in a row' => ['<ul>{#each list as r (r.id)}<Tag text={r.name} />{/each}</ul>', 'Put an element around <Tag>'],
            'listening' => ['<Tag text="a" on:click={n += 1} />', 'printed once'],
            'content' => ['<Tag text="a">x</Tag>', 'between the tags'],
            'unknown' => ['<Nope />', 'Unknown component <Nope>'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakes(string $markup, string $message): void
    {
        try {
            $deep = "<Server>\n  prop array \$deep = [];\n</Server>\n<Live>\n  fromServer deep: [{id: number, lines: [{id: number, qty: number}]}];\n</Live>\n<div>$markup</div>\n";
            self::compile(['Tag' => self::TAG, 'Chart' => self::MAP, 'Box' => str_contains($markup, 'deep') ? $deep : self::live($markup)]);
            $this->fail('nothing was refused');
        } catch (CompileError $e) {
            $this->assertStringContainsString($message, $e->getMessage() . implode(' ', array_column($e->diagnostics, 'message')));
        }
    }

    public function testAChildWithAPictureTakesOnlyWhatStays(): void
    {
        $card = "<Server>\n  prop array \$item;\n</Server>\n<Live>\n  fromServer item: {id: number, name: text, src: text, qty: number};\n</Live>\n<li><Image src={item.src} alt={item.name} /></li>\n";
        [, $class] = self::compile(['Card' => $card, 'Box' => self::live('<ul>{#each list as r (r.id)}<Card item={r} />{/each}</ul>')]);
        $this->assertStringContainsString('src="/pen.jpg"', (new Renderer(null))->component($class, ['list' => [['id' => 1, 'name' => 'Pen', 'src' => '/pen.jpg', 'qty' => 1]]], []));

        $this->expectException(CompileError::class);
        $this->expectExceptionMessage("cannot follow 'rows'");
        self::compile(['Card' => $card, 'Box' => self::live('<Card item={rows[0]} />', "state rows = [{id: 1, name: 'a', src: 'b', qty: 1}];")]);
    }
}
