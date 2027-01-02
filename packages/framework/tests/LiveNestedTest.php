<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Runtime\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Live components inside live components. */
final class LiveNestedTest extends TestCase
{
    private static int $next = 0;

    private const ROW = "<Server>\n  prop array \$item;\n  prop int \$step = 7;\n</Server>\n<Live>\n  fromServer item: {id: number, name: text}, step: number;\n  state n = 0;\n</Live>\n<li><button on:click={n += step; emit('picked', item.name)}>+</button> <b>{n}</b> <span>{item.name}</span></li>\n<style>li { color: red; }</style>\n";

    private const BOARD = "<Live>\n  state rows = [{id: 1, name: 'Pen'}];\n  state last = '';\n</Live>\n<div><p>{last}</p><ul>{#each rows as r (r.id)}<Row item={r} step={2} on:picked={last = event} />{/each}</ul></div>\n";

    /** @param array<string, string> $sources by component name */
    private static function compile(array $sources): array
    {
        $map = new ComponentMap('Nested' . ++self::$next . '_');
        foreach ($sources as $name => $source) {
            $map->add($name, "src/components/$name.mor", $source);
        }
        $classes = [];
        foreach ($sources as $name => $source) {
            $classes[$name] = $class = $map->className($name);
            $code = (new Compiler($map))->compile($source, "src/components/$name.mor", $class);
            $file = tempnam(sys_get_temp_dir(), 'live');
            file_put_contents($file, $code);
            require $file;
            unlink($file);
        }

        return [$classes, $map];
    }

    private static function render(array $sources, string $name, array $props = []): string
    {
        [$classes] = self::compile($sources);

        return (new Renderer())->component($classes[$name], $props, []);
    }

    public function testAChildIsPrintedInsideItsParentAndStartedByIt(): void
    {
        $html = self::render(['Row' => self::ROW, 'Board' => self::BOARD], 'Board');

        $this->assertStringContainsString('<li data-s-', $html);
        $this->assertStringContainsString('data-live="', $html);
        $this->assertStringContainsString('<!--m:', $html);
        $this->assertStringContainsString('>Pen<!--/m-->', $html);
        $this->assertSame(1, substr_count($html, 'data-island'));
        $this->assertStringNotContainsString('data-props="{&quot;item', $html);
    }

    public function testADefaultTheParentLeftOutIsKeptForTheBrowser(): void
    {
        $row = "<Server>\n  prop string \$label = 'kept';\n  prop string \$secret = 'hidden-77';\n</Server>\n<Live>\n  fromServer label: text;\n</Live>\n<b>{label}</b>\n";
        $html = self::render(['Tag' => $row, 'Holder' => "<Live>\n  state n = 0;\n</Live>\n<div><Tag /></div>\n"], 'Holder');

        $this->assertStringContainsString('data-props="{&quot;label&quot;:&quot;kept&quot;}"', $html);
        $this->assertStringNotContainsString('hidden-77', $html);
    }

    public function testTheParentImportsTheChildByItsHash(): void
    {
        [, $map] = self::compile(['Row' => self::ROW, 'Board' => self::BOARD]);
        $module = Compiler::island(self::BOARD, 'src/components/Board.mor', 'en', $map);

        $this->assertMatchesRegularExpression("~import \{ mount as c_Row \} from './row-[0-9a-f]+\.js';~", $module['code']);

        [, $other] = self::compile(['Row' => str_replace('>+<', '>add<', self::ROW), 'Board' => self::BOARD]);
        $this->assertNotSame($module['url'], Compiler::island(self::BOARD, 'src/components/Board.mor', 'en', $other)['url']);
    }

    public function testTheStylesOfAChildAreSentWhenItsListIsEmpty(): void
    {
        $empty = str_replace("[{id: 1, name: 'Pen'}]", '[]', str_replace('state rows =', 'state rows: [{id: number, name: text}] =', self::BOARD));
        [$classes] = self::compile(['Row' => self::ROW, 'Board' => $empty]);
        $map = new ComponentMap();
        $layout = 'NestedLayout' . ++self::$next;
        $file = tempnam(sys_get_temp_dir(), 'live');
        file_put_contents($file, (new Compiler($map))->compile("<html><head></head><body><slot /></body></html>\n", 'src/layouts/main.mor', $layout));
        require $file;
        unlink($file);

        $this->assertStringContainsString('color: red', (new Renderer())->page($classes['Board'], $layout));
    }

    public static function mistakes(): array
    {
        $board = static fn (string $use, string $before = '') => "<Live>\n  state n = 1;\n  state word = 'a';\n  $before\n  state rows = [{id: 1, name: 'Pen'}];\n</Live>\n<div>$use</div>\n";

        return [
            'client' => [$board('<Row item={rows[0]} client="load" />'), 'outermost live component starts it'],
            'unknown prop' => [$board('<Row item={rows[0]} stp={1} />'), "name it in fromServer of <Row>"],
            'required' => [$board('<Row />'), 'requires prop'],
            'shape' => [$board('<Row item={rows[0]} step={word} />'), 'holds a number, not text'],
            'in a list' => [$board('<ul>{#each rows as r (r.id)}<Row item={r} />{/each}</ul>'), 'pass step={…}'],
            'content' => [$board('<Row item={rows[0]}>hi</Row>'), 'between the tags'],
            'bind' => [$board('<Row item={rows[0]} bind:step={n} />'), 'pass step={'],
            'no such event' => [$board('<Row item={rows[0]} on:gone={n = 2} />'), "does not emit 'gone': it emits picked"],
            'event taken' => [$board('<Row item={rows[0]} on:picked={n = 2} />', "state event = 1;"), "'event' is what <Row> sends"],
            'emit name' => [$board('<button on:click={emit(word)}>b</button>'), 'emit'],
            'emit declared' => [$board('<b>{n}</b>', "state emit = 1;"), 'name of a function'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testMistakesAreSaidInTheParent(string $board, string $message): void
    {
        try {
            self::compile(['Row' => self::ROW, 'Board' => $board]);
            $this->fail('nothing was refused');
        } catch (CompileError $e) {
            $this->assertStringContainsString($message, $e->getMessage() . implode(' ', array_column($e->diagnostics, 'message')));
        }
    }

    public function testAComponentInsideItselfIsRefused(): void
    {
        $self = static fn (string $other) => "<Live>\n  state n = 0;\n</Live>\n<div>{#if n > 0}<$other />{/if}</div>\n";

        foreach ([['A' => $self('A')], ['A' => $self('B'), 'B' => $self('A')]] as $sources) {
            try {
                self::compile($sources);
                $this->fail('nothing was refused');
            } catch (CompileError $e) {
                $this->assertStringContainsString('is inside itself', $e->getMessage());
            }
        }
    }
}
