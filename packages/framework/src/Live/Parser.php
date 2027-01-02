<?php
namespace Mortise\Live;

use Mortise\Code;
use Mortise\CompileError;

/** The live language: JavaScript's look, and only what PHP can also do in the same way. */
final class Parser
{
    /** Function names and how many values each takes. */
    public const FUNCTIONS = [
        'length' => [1, 1], 'filter' => [2, 2], 'map' => [2, 2], 'find' => [2, 2], 'some' => [2, 2], 'every' => [2, 2],
        'sum' => [1, 2], 'sort' => [1, 2], 'slice' => [2, 3], 'includes' => [2, 2], 'join' => [2, 2],
        'toLowerCase' => [1, 1], 'toUpperCase' => [1, 1], 'trim' => [1, 1], 'round' => [1, 1], 'floor' => [1, 1], 'min' => [1, 99], 'max' => [1, 99],
        'formatMoney' => [2, 2], 'formatNumber' => [2, 2], 'addItem' => [2, 2], 'removeItem' => [2, 2], 'updateItem' => [3, 3],
    ];
    /** Loosest first. */
    private const LEVELS = [['??'], ['||'], ['&&'], ['==', '===', '!=', '!=='], ['<', '<=', '>', '>='], ['+', '-'], ['*', '/', '%']];
    private const ARITHMETIC = ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div', '%' => 'mod'];
    private const WORDS = [
        'for' => 'There are no loops: use map or filter',
        'while' => 'There are no loops: use map or filter',
        'function' => 'There are no functions of your own: declare an action, or a computed value',
        'new' => 'Objects cannot be created here: prepare the value in <Server>',
        'return' => 'Write the value itself, without return',
        'let' => 'Declare it with state or computed',
        'const' => 'Declare it with state or computed',
        'var' => 'Declare it with state or computed',
        'if' => 'Write a ? b : c',
        'this' => 'Write the name alone, without this',
        'class' => 'There are no classes',
        'await' => 'Nothing waits here',
        'async' => 'Nothing waits here',
        'typeof' => 'Values have one declared type, so typeof is not needed',
        'undefined' => 'Write null',
    ];
    private const TOKEN = '~\G(?:(?<space>\s+|//[^\n]*|/\*.*?\*/)|(?<number>\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)'
        . '|(?<text>\'(?:[^\'\\\\\n]|\\\\.)*+\'|"(?:[^"\\\\\n]|\\\\.)*+")|(?<name>[A-Za-z_]\w*)'
        . '|(?<sign>===|!==|=>|==|!=|<=|>=|&&|\|\||\?\?|\+=|-=|\+\+|--|[-+*/%<>!?:.,;()\[\]{}=$]))~s';

    /** Far above what a component needs, and low enough that nothing runs out of memory or stack. */
    private const MOST_TOKENS = 10000;
    private const DEEPEST = 100;

    private int $depth = 0;
    /** @var list<array{type: string, text: string, line: int}> */
    private array $tokens = [];
    private int $at = 0;

    private function __construct(string $code, private readonly string $file, private int $line)
    {
        if (!preg_match('//u', $code)) {
            $this->fail('The text is not valid UTF-8', $this->line);
        }
        for ($i = 0; $i < strlen($code); $i += strlen($m[0])) {
            if (count($this->tokens) > self::MOST_TOKENS) {
                $this->fail('This code is too long: split the component', $this->line);
            }
            if (!preg_match(self::TOKEN, $code, $m, 0, $i)) {
                $this->fail('Unexpected ' . (preg_match('/\G./u', $code, $c, 0, $i) ? "'{$c[0]}'" : 'character'), $this->line);
            }
            foreach (['number', 'text', 'name', 'sign'] as $type) {
                if (($m[$type] ?? '') !== '') {
                    $this->tokens[] = ['type' => $type, 'text' => $m[0], 'line' => $this->line];
                }
            }
            $this->line += substr_count($m[0], "\n");
        }
    }

    public static function expression(string $code, string $file, int $line): Node
    {
        $parser = new self($code, $file, $line);
        $node = $parser->value();
        $parser->end();

        return $node;
    }

    /** @return list<Node> what a handler does: "assign" and "call" nodes */
    public static function statements(string $code, string $file, int $line): array
    {
        $parser = new self($code, $file, $line);
        $all = [];
        do {
            $all[] = $parser->statement();
        } while ($parser->take(';') && $parser->peek() !== null);
        $parser->end();

        return $all;
    }

    public static function block(string $code, string $file, int $line): LiveBlock
    {
        $parser = new self($code, $file, $line);
        $block = new LiveBlock();
        $seen = [];
        $declare = function () use ($parser, &$seen): string {
            $name = $parser->name();
            if (isset($seen[$name]) || isset(self::FUNCTIONS[$name]) || $name === 'emit' || $name === 'retry') {
                $parser->fail(isset($seen[$name]) ? "'$name' is declared twice" : "'$name' is the name of a function");
            }
            $seen[$name] = true;

            return $name;
        };
        while ($parser->peek() !== null) {
            $kind = $parser->name();
            if ($kind === 'fromServer') {
                do {
                    $name = $declare();
                    $parser->expect(':');
                    $block->fromServer[$name] = $parser->shape();
                } while ($parser->take(','));
            } elseif ($kind === 'state') {
                $name = $declare();
                $shape = $parser->take(':') ? $parser->shape() : null;
                $parser->expect('=');
                $block->state[$name] = [$parser->value(), $shape];
            } elseif ($kind === 'shared' || $kind === 'saved') {
                $name = $declare();
                if (!$parser->take(':')) {
                    $parser->fail("Say what it holds: $kind $name: [shape] = …");
                }
                $shape = $parser->shape();
                $parser->expect('=');
                $value = $parser->value();
                if (!self::fixed($value)) {
                    $parser->fail("$kind $name starts with a fixed value, such as [] or 0: use computed for one that follows others");
                }
                $block->shared[$name] = [$value, $shape];
                if ($kind === 'saved') {
                    $block->saved[$name] = true;
                }
            } elseif ($kind === 'fetch') {
                $name = $declare();
                $example = "fetch $name: [shape] from '/$name.json'";
                if (!$parser->take(':')) {
                    $parser->fail("Say what it holds: $example");
                }
                $shape = $parser->shape();
                if ($parser->peek() !== 'from') {
                    $parser->fail("Write $example");
                }
                $parser->name();
                if ($shape->kind === 'record' && ($taken = array_intersect(['loading', 'error'], array_keys($shape->fields)))) {
                    $parser->fail("A fetched record cannot have a field called " . reset($taken) . ": $name." . reset($taken) . ' is about the request');
                }
                $address = $parser->value();
                $parser->ofThisSite($address);
                $block->fetch[$name] = [$address, $shape];
            } elseif ($kind === 'computed') {
                $name = $declare();
                $parser->expect('=');
                $block->computed[$name] = $parser->value();
            } elseif ($kind === 'action') {
                $name = $declare();
                $params = [];
                // With nothing to pass, the brackets may be left out.
                $open = $parser->take('(');
                while ($open && !$parser->take(')')) {
                    $param = $parser->name();
                    if (in_array($param, $params, true)) {
                        $parser->fail("'$param' is a parameter twice");
                    }
                    $params[] = $param;
                    if (!$parser->take(',')) {
                        $parser->expect(')');
                        break;
                    }
                }
                $parser->expect('=');
                $block->actions[$name] = [$params, $parser->statement()];
            } elseif (($previous ?? null) === 'action' && in_array($parser->peek(), ['=', '+=', '-=', '('], true)) {
                $parser->fail("An action makes one change, so '$kind' cannot follow it here. Write the changes in the event, as in on:click={a = 0; b = 0}, or declare an action for each");
            } else {
                $parser->fail("'$kind' cannot start a declaration: write fromServer, state, shared, saved, fetch, computed or action");
            }
            if ($parser->peek() !== null) {
                $parser->expect(';');
            }
            $previous = $kind;
        }
        // Also what is declared further down.
        foreach ($block->actions as $name => [$params]) {
            if ($taken = array_intersect($params, array_keys($seen))) {
                $parser->fail("action $name cannot call its parameter '" . reset($taken) . "': that name is declared already");
            }
        }

        foreach ($block->computed as $name => $value) {
            $block->computed[$name] = $block->read($value);
        }
        foreach ($block->actions as $name => [$params, $statement]) {
            $block->actions[$name] = [$params, $block->read($statement)];
        }

        return $block;
    }

    /** The fixed start of an address; what follows it is checked by the browser. */
    private function ofThisSite(Node $node): void
    {
        if ($node->type === 'cond' || $node->type === 'coalesce') {
            array_map($this->ofThisSite(...), array_slice($node->args, $node->type === 'cond' ? 1 : 0));
        } elseif ($node->type === 'op' && $node->value === 'add') {
            $this->ofThisSite($node->args[0]);
        } elseif ($node->type === 'literal' && is_string($node->value)) {
            if (!preg_match('~^/(?![/\\\\])~', $node->value)) {
                $this->fail("fetch reads files of this site: write '/prices.json' for public/prices.json. For another site, read it in load() of <Server>", $node->line);
            }
            if (preg_match('~\\\\|/\.\.(?:[/?#]|$)~', $node->value)) {
                $this->fail("An address cannot go up with .. or hold a backslash: name the file from public/", $node->line);
            }
            if (str_starts_with($node->value, '/public/')) {
                $this->fail("A file in public/ is served without that folder: write it without /public", $node->line);
            }
        }
    }

    /** No names: every component that shares a value starts it the same. */
    private static function fixed(Node $node): bool
    {
        if (!in_array($node->type, ['literal', 'list', 'record'], true) && !($node->type === 'op' && $node->value === 'neg')) {
            return false;
        }

        return array_filter($node->args, fn (Node $arg) => !self::fixed($arg)) === [];
    }

    private function shape(): Shape
    {
        if ($this->take('[')) {
            $item = $this->shape();
            $this->expect(']');

            return new Shape('list', $item);
        }
        if ($this->take('{')) {
            $fields = [];
            while (!$this->take('}')) {
                $name = $this->name();
                if ($name === '__proto__') {
                    $this->fail('__proto__ cannot be a field: call it something else');
                }
                $this->expect(':');
                $fields[$name] = $this->shape();
                if (!$this->take(',')) {
                    $this->expect('}');
                    break;
                }
            }

            return new Shape('record', fields: $fields);
        }
        $kind = $this->name();

        return in_array($kind, ['number', 'text', 'bool'], true) ? new Shape($kind)
            : $this->fail("'$kind' is not a shape: write number, text, bool, [shape] or {name: shape}");
    }

    private function statement(): Node
    {
        $line = $this->lineHere();
        $target = $this->value(assignable: true);
        $sign = $this->peek();
        if (in_array($sign, ['=', '+=', '-='], true)) {
            $this->at++;
            $field = $target->type === 'op' && $target->value === 'get' && $target->args[0]->type === 'name' && $target->args[1]->type === 'literal';
            if ($target->type !== 'name' && !$field) {
                $this->fail('Only a state value or a field of one, such as item.qty, can be changed', $line);
            }

            return new Node('assign', $sign, [$target, $this->value()], $line);
        }

        return $target->type === 'call' && !isset(self::FUNCTIONS[$target->value])
            ? $target
            : $this->fail('An event changes state, as in count += 1, or runs an action', $line);
    }

    private function value(bool $assignable = false): Node
    {
        $node = $this->binary(0);
        if ($this->take('?')) {
            $yes = $this->value();
            $this->expect(':');
            $node = new Node('cond', null, [$node, $yes, $this->value()], $node->line);
        }
        $sign = $this->peek();
        if (!$assignable && in_array($sign, ['=', '+=', '-='], true)) {
            $this->fail('An expression only calculates: change state in an event, such as on:click={count += 1}');
        }

        return $node;
    }

    private function binary(int $level): Node
    {
        if ($level === count(self::LEVELS)) {
            return $this->unary();
        }
        $left = $this->binary($level + 1);
        while (in_array($sign = $this->peek(), self::LEVELS[$level], true)) {
            $line = $this->lineHere();
            $this->at++;
            $right = $this->binary($level + 1);
            $call = static fn (string $name, Node ...$args) => new Node('op', $name, $args, $line);
            $left = match ($sign) {
                '??' => new Node('coalesce', null, [$left, $right], $line),
                '||' => new Node('or', null, [$left, $right], $line),
                '&&' => new Node('and', null, [$left, $right], $line),
                '==', '===' => $call('eq', $left, $right),
                '!=', '!==' => $call('not', $call('eq', $left, $right)),
                '<' => $call('lt', $left, $right),
                '>' => $call('lt', $right, $left),
                '<=' => $call('lte', $left, $right),
                '>=' => $call('lte', $right, $left),
                default => $call(self::ARITHMETIC[$sign], $left, $right),
            };
        }

        return $left;
    }

    private function unary(): Node
    {
        // Every kind of nesting passes through here.
        if (++$this->depth > self::DEEPEST) {
            $this->fail('This is nested too deeply: use computed values');
        }
        $node = $this->prefixed();
        $this->depth--;

        return $node;
    }

    private function prefixed(): Node
    {
        $line = $this->lineHere();
        if ($this->take('!')) {
            return new Node('op', 'not', [$this->unary()], $line);
        }
        if ($this->take('-')) {
            return new Node('op', 'neg', [$this->unary()], $line);
        }

        return $this->postfix();
    }

    private function postfix(): Node
    {
        $node = $this->primary();
        while (true) {
            $line = $this->lineHere();
            if ($this->take('.')) {
                $name = $this->name();
                if ($this->take('(')) {
                    $node = $this->method($node, $name, $line);
                } else {
                    $node = new Node('op', 'get', [$node, new Node('literal', $name, line: $line)], $line);
                }
            } elseif ($this->take('[')) {
                $node = new Node('op', 'get', [$node, $this->value()], $line);
                $this->expect(']');
            } elseif (in_array($this->peek(), ['++', '--'], true)) {
                $this->fail('Write ' . ($node->type === 'name' ? $node->value : 'the value') . ($this->peek() === '++' ? ' += 1' : ' -= 1'));
            } else {
                return $node;
            }
        }
    }

    /** "a.f(x)" is f(a, x); names from other languages get the one to write instead. */
    private function method(Node $on, string $name, int $line): Node
    {
        $args = $this->arguments();
        $written = fn (Node $n) => $n->type === 'name' ? $n->value : ($n->type === 'literal' ? json_encode($n->value) : '…');
        $list = implode(', ', array_map($written, $args));
        if ($on->type === 'name' && $on->value === 'Math') {
            $this->fail(isset(self::FUNCTIONS[$name]) ? "There is no Math: write $name($list)" : "There is no Math.$name", $line);
        }
        $other = ['toFixed' => 'formatNumber', 'push' => 'addItem', 'concat' => 'addItem', 'reduce' => 'sum', 'indexOf' => 'includes', 'substring' => 'slice', 'toLocaleString' => 'formatNumber'][$name] ?? null;
        if ($other !== null) {
            $this->fail("There is no .$name: write $other(" . $written($on) . ($list === '' ? '' : ", $list") . ')', $line);
        }
        if (!isset(self::FUNCTIONS[$name])) {
            $this->fail("There is no .$name()", $line);
        }

        return new Node('call', $name, [$on, ...$args], $line);
    }

    /** @return list<Node> after "(", through ")" */
    private function arguments(): array
    {
        $args = [];
        while (!$this->take(')')) {
            $args[] = $this->argument();
            if (!$this->take(',')) {
                $this->expect(')');
                break;
            }
        }

        return $args;
    }

    /** Only here can "x => …" stand. */
    private function argument(): Node
    {
        $line = $this->lineHere();
        $bare = $this->peek(1) === '=>';
        $wrapped = $this->peek() === '(' && $this->peek(2) === ')' && $this->peek(3) === '=>';
        if (!$bare && !$wrapped) {
            return $this->value();
        }
        $this->at += $wrapped ? 1 : 0;
        $param = $this->name();
        $this->at += $wrapped ? 1 : 0;
        $this->expect('=>');
        if ($this->peek() === '{') {
            $this->fail("After => comes one value, not a block; for a record write $param => ({…})");
        }

        return new Node('lambda', $param, [$this->value()], $line);
    }

    private function primary(): Node
    {
        $token = $this->tokens[$this->at] ?? $this->fail('The expression ends too early');
        $line = $token['line'];
        $this->at++;
        if ($token['type'] === 'number') {
            $number = (float) $token['text'];

            return is_finite($number) ? new Node('literal', $number, line: $line) : $this->fail('This number is too large', $line);
        }
        if ($token['type'] === 'text') {
            return new Node('literal', self::unquoted($token['text']), line: $line);
        }
        if ($token['type'] === 'name') {
            $name = $token['text'];
            if (isset(self::WORDS[$name])) {
                $this->fail(self::WORDS[$name], $line);
            }
            if (in_array($name, ['true', 'false', 'null'], true)) {
                return new Node('literal', ['true' => true, 'false' => false, 'null' => null][$name], line: $line);
            }

            if ($this->peek() === '=>') {
                $this->fail($this->peek(1) === '{'
                    ? "After => comes one value, not a block; for a record write $name => ({…})"
                    : "=> stands only inside a function, as in filter(list, $name => …)", $line);
            }

            return $this->take('(') ? new Node('call', $name, $this->arguments(), $line) : new Node('name', $name, line: $line);
        }
        switch ($token['text']) {
            case '(':
                $node = $this->value();
                $this->expect(')');

                return $node;
            case '[':
                $items = [];
                while (!$this->take(']')) {
                    $items[] = $this->value();
                    if (!$this->take(',')) {
                        $this->expect(']');
                        break;
                    }
                }

                return new Node('list', null, $items, $line);
            case '{':
                $keys = $values = [];
                while (!$this->take('}')) {
                    $key = $this->tokens[$this->at] ?? $this->fail('The record ends too early');
                    $keys[] = match ($key['type']) {
                        'text' => self::unquoted($key['text']),
                        'name' => $key['text'],
                        default => $this->fail('A record key is a name or text'),
                    };
                    $this->at++;
                    $this->expect(':');
                    $values[] = $this->value();
                    if (!$this->take(',')) {
                        $this->expect('}');
                        break;
                    }
                }

                return new Node('record', $keys, $values, $line);
            case '$':
                $this->fail('Names have no $ here: write ' . ($this->peek() ?? 'the name'), $line);
        }
        $this->fail("Unexpected '{$token['text']}'", $line);
    }

    private static function unquoted(string $text): string
    {
        return preg_replace_callback('/\\\\(.)/su', fn ($m) => ['n' => "\n", 't' => "\t", 'r' => "\r"][$m[1]] ?? $m[1], substr($text, 1, -1));
    }

    private function name(): string
    {
        $token = $this->tokens[$this->at] ?? null;
        if (($token['type'] ?? null) !== 'name') {
            $this->fail($token === null ? 'A name is missing at the end' : "A name was expected, not '{$token['text']}'");
        }
        $this->at++;

        return $token['text'];
    }

    private function peek(int $ahead = 0): ?string
    {
        return $this->tokens[$this->at + $ahead]['text'] ?? null;
    }

    private function take(string $sign): bool
    {
        if ($this->peek() !== $sign) {
            return false;
        }
        $this->at++;

        return true;
    }

    private function expect(string $sign): void
    {
        if (!$this->take($sign)) {
            $this->fail($this->peek() === null ? "The code ends too early: '$sign' is missing" : "'$sign' was expected, not '{$this->peek()}'");
        }
    }

    private function end(): void
    {
        if ($this->peek() !== null) {
            $this->fail("Unexpected '{$this->peek()}'");
        }
    }

    private function lineHere(): int
    {
        return $this->tokens[$this->at]['line'] ?? $this->line;
    }

    private function fail(string $message, ?int $line = null): never
    {
        throw CompileError::at(Code::LiveSyntax, $this->file, $line ?? $this->lineHere(), $message);
    }
}
