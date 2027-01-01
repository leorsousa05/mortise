<?php
namespace Mortise\Tests;

use Mortise\Live\Parser;
use Mortise\Live\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiveTypesTest extends TestCase
{
    private const BLOCK = "fromServer products: [{id: number, name: text, price: number}];\nstate count = 0;\nstate search = '';\nstate open = false;\n"
        . "state cart: [{id: number, qty: number}] = [];\n";

    /** @return list<string> */
    private static function problems(string $code): array
    {
        return array_map(fn ($d) => $d->message, Types::check(Parser::block(self::BLOCK . $code, 'a.mor', 1)));
    }

    public function testAGoodBlockHasNoProblems(): void
    {
        $this->assertSame([], self::problems(
            "computed found = products.filter(p => toLowerCase(p.name).includes(toLowerCase(search)));\n"
            . "computed total = sum(cart, i => i.qty);\ncomputed label = total > 0 ? formatMoney(total, 'EUR') : 'Empty ' + count;\n"
            . "computed first = found[0].name ?? 'none';\ncomputed n = found.length + length(search);\n"
            . "action add(id) = cart = addItem(cart, {id: id, qty: 1});\naction more() = count += 1;\n"
            . 'action show() = open = !open;'
        ));
    }

    public static function mistakes(): array
    {
        return [
            ["computed a = 'a' * 2;", "'*' needs numbers, not text"],
            ['computed a = cont + 1;', "did you mean 'count'?"],
            ['computed a = products[0].cost;', 'no field cost; it has id, name, price'],
            ["computed a = count ? 'y' : 'n';", 'write count > 0'],
            ['computed a = products.filter(p => p.name);', "write p.name != ''"],
            ['computed a = true + 1;', 'Cannot add bool and number'],
            ["computed a = count == '1';", 'never equal'],
            ['computed a = roud(count);', "did you mean 'round'?"],
            ['computed a = round(count, 2);', 'round takes 1 value'],
            ['computed a = filter(products, count);', 'write x => …'],
            ['action a() = count = search;', 'holds a number, not text'],
            ['action a() = products = [];', 'comes from the server'],
            ['computed b = 1; action a() = b = 2;', 'is computed'],
            ['action a() = cart = addItem(cart, {id: 1});', 'holds'],
            ['action a() = nope(1);', 'no action'],
            ['state empty = [];', 'write state empty: [shape] = []'],
            ['computed a = sub(1);', "no function 'sub'"],
            ['computed a = not();', "no function 'not'"],
            ['computed a = get(1);', "no function 'get'"],
            ['computed a = add(1, 2, 3);', "no function 'add'"],
            ["computed a = join(['x'], true);", 'join needs'],
            ['computed a = {b: 1}[true];', 'A key is a number or text'],
            ['action a() = cart[0] = {id: 1, qty: 1};', 'Only a field of a record'],
            ['action a() = cart.length = 5;', 'Only a field of a record'],
            ['action a() = search.length += 1;', 'Only a field of a record'],
        ];
    }

    #[DataProvider('mistakes')]
    public function testFindsAndExplains(string $code, string $advice): void
    {
        $problems = self::problems($code);
        $this->assertCount(1, $problems, implode("\n", $problems));
        $this->assertStringContainsString($advice, $problems[0]);
    }

    public function testAFieldThatStartsEmptyCanBeFilled(): void
    {
        $this->assertSame([], self::problems("state s = {id: null, l: []};\naction a() = s.id = 5;\naction b() = s.l = addItem(s.l, 1);"));
    }

    public function testOnlyDeclaredFieldsAreSent(): void
    {
        $shape = Parser::block('fromServer a: [{id: number, name: text}];', 'a.mor', 1)->fromServer['a'];
        $picked = $shape->pick([7 => ['id' => 1, 'cost' => 9, 'email' => 'x']]);

        $this->assertSame('[{"id":1.0,"name":null}]', json_encode($picked, JSON_PRESERVE_ZERO_FRACTION));
    }

    public function testAWrongTypeFromTheServerIsAnError(): void
    {
        $shape = Parser::block('fromServer a: [{id: number}];', 'a.mor', 1)->fromServer['a'];
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('Expected number');
        $shape->pick([['id' => '1']]);
    }
}
