<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Live\Node;
use Mortise\Live\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiveParserTest extends TestCase
{
    /** The tree written as nested calls, without line numbers. */
    private static function tree(Node $n): string
    {
        $args = array_map(self::tree(...), $n->args);

        return match ($n->type) {
            'literal' => json_encode($n->value, JSON_PRESERVE_ZERO_FRACTION),
            'name' => $n->value,
            'call', 'op' => $n->value . '(' . implode(',', $args) . ')',
            'lambda' => "{$n->value}=>{$args[0]}",
            'record' => '{' . implode(',', array_map(fn ($k, $v) => "$k:$v", $n->value, $args)) . '}',
            default => $n->type . '(' . implode(',', $args) . ')',
        };
    }

    public static function trees(): array
    {
        return [
            ['1 + 2 * 3', 'add(1.0,mul(2.0,3.0))'],
            ['(1 + 2) * 3', 'mul(add(1.0,2.0),3.0)'],
            ['a === b', 'eq(a,b)'],
            ['a !== b', 'not(eq(a,b))'],
            ['a > b', 'lt(b,a)'],
            ['a.includes(b)', 'includes(a,b)'],
            ['a.b[0]', 'get(get(a,"b"),0.0)'],
            ['list.filter(p => p.on)', 'filter(list,p=>get(p,"on"))'],
            ['{id: p.id, qty: 1}', '{id:get(p,"id"),qty:1.0}'],
            ['x ?? y || z && !w', 'coalesce(x,or(y,and(z,not(w))))'],
            ['a ? 1 : b ? 2 : 3', 'cond(a,1.0,cond(b,2.0,3.0))'],
            ["'it\\'s' + \"\\n\"", 'add("it\'s","\n")'],
        ];
    }

    #[DataProvider('trees')]
    public function testReads(string $code, string $tree): void
    {
        $this->assertSame($tree, self::tree(Parser::expression($code, 'a.mor', 1)));
    }

    public function testSaysThatAnActionMakesOneChange(): void
    {
        foreach (['milk = 0', 'milk += 1', 'add(1)'] as $second) {
            try {
                Parser::block("action clear() = bread = 0; $second;", 'a.mor', 1);
                $this->fail("$second was read");
            } catch (CompileError $e) {
                $this->assertStringContainsString('An action makes one change', $e->getMessage(), $second);
            }
        }
    }

    public static function mistakes(): array
    {
        return [
            ['for (x of y) {}', 'E033', 'use map or filter'],
            ['function a() {}', 'E033', 'action'],
            ['x => { return 1 }', 'E033', 'x => ({'],
            ['new Date()', 'E033', 'Server'],
            ['Math.round(x)', 'E033', 'write round(x)'],
            ['x.toFixed(2)', 'E033', 'write formatNumber(x, 2)'],
            ['list.push(a)', 'E033', 'write addItem(list, a)'],
            ['$count', 'E033', 'write count'],
            ['count = 1', 'E033', 'only calculates'],
            ['count++', 'E033', 'Write count += 1'],
            ['a +', 'E033', 'ends too early'],
            ['1e999', 'E033', 'too large'],
            ['{(: 1}', 'E033', 'record key'],
            ["'\xFF'", 'E033', 'UTF-8'],
            [str_repeat('(', 100000), 'E033', 'too long'],
            [str_repeat('!', 500) . 'a', 'E033', 'nested too deeply'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testSaysWhatToWrite(string $code, string $expected, string $advice): void
    {
        try {
            Parser::expression($code, 'a.mor', 4);
            $this->fail("$code was accepted");
        } catch (CompileError $e) {
            $this->assertSame($expected, $e->diagnostic->code);
            $this->assertSame(4, $e->diagnostic->line);
            $this->assertStringContainsString($advice, $e->diagnostic->message);
        }
    }

    public function testStatements(): void
    {
        $all = Parser::statements('count += 1; item.qty = 2; add(p);', 'a.mor', 1);
        $this->assertSame(['+=', '=', 'call'], array_map(fn ($s) => $s->type === 'assign' ? $s->value : $s->type, $all));
    }

    public function testBlock(): void
    {
        $block = Parser::block("\n  // what the browser gets\n  fromServer products: [{id: number, name: text}];\n  state search = '';\n"
            . "  state cart: [number] = [];\n  computed n = length(cart);\n  action add(id) = cart = addItem(cart, id);\n", 'a.mor', 10);

        $this->assertSame('[{id: number, name: text}]', (string) $block->fromServer['products']);
        $this->assertSame(['search', 'cart'], array_keys($block->state));
        $this->assertSame('[number]', (string) $block->state['cart'][1]);
        $this->assertSame(['n'], array_keys($block->computed));
        $this->assertSame(['id'], $block->actions['add'][0]);
        $this->assertSame(15, $block->computed['n']->line);
    }

    public function testParametersAreSeparateNames(): void
    {
        foreach (['action f(x, x) = a = x;', 'action f(x y) = a = x;', 'state n = 0; action f(n) = n = 1;', 'action f(n) = c = n; state n = 0;'] as $code) {
            try {
                Parser::block($code, 'a.mor', 1);
                $this->fail("$code was accepted");
            } catch (CompileError $e) {
                $this->assertSame('E033', $e->diagnostic->code);
            }
        }
    }

    public function testAnEventMustDoSomething(): void
    {
        $this->expectExceptionMessage('changes state');
        Parser::statements('1 + 2', 'a.mor', 1);
    }

    public function testANameIsDeclaredOnce(): void
    {
        $this->expectExceptionMessage('declared twice');
        Parser::block('state a = 1; computed a = 2;', 'a.mor', 1);
    }
}
