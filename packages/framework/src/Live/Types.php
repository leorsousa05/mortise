<?php
namespace Mortise\Live;

use Mortise\Code;
use Mortise\Diagnostic;

/** Checks a <Live> block against the shapes it declares. */
final class Types
{
    /** @var list<Diagnostic> */
    private array $problems = [];
    /** @var array<string, Shape> */
    private array $scope = [];
    /** @var array<string, true> every field that an event or a bind: assigns */
    public array $changed = [];
    /** @var array<string, string> why a name cannot be changed */
    private array $fixed = [];
    /** @var list<array{array<string, Shape>, array<string, string>}> */
    private array $outer = [];
    /** @var array<string, Shape> what each emit() sends, complete once the markup was read */
    public array $emits = [];

    private function __construct(private readonly string $file, private readonly LiveBlock $block) {}

    /** @return list<Diagnostic> */
    public static function check(LiveBlock $block, string $file = 'a.mor'): array
    {
        return self::of($block, $file)->problems();
    }

    /** Read once, then asked about each expression of the markup. */
    public static function of(LiveBlock $block, string $file = 'a.mor'): self
    {
        $types = new self($file, $block);
        $types->read();

        return $types;
    }

    /** @return list<Diagnostic> */
    public function problems(): array
    {
        return $this->problems;
    }

    public function value(Node $node): Shape
    {
        return $this->shape($node);
    }

    /** @param array<string, Shape> $locals */
    public function event(Node $statement, array $locals = []): void
    {
        $outer = $this->scope;
        $this->scope = $locals + $this->scope;
        $this->statement($statement);
        $this->scope = $outer;
    }

    public function has(string $name): bool
    {
        return isset($this->scope[$name]);
    }

    /** A value handed to a component: a record may have more fields than are read there. */
    public function accepts(Shape $to, Shape $from, string $what, int $line): void
    {
        if (!self::fits($to, $from, true)) {
            $this->problem("$what holds a $to, not $from", $line);
        }
    }

    /** Adds the item of an {#each}, until leave(). */
    public function enter(string $name, Shape $shape, int $line): void
    {
        $this->outer[] = [$this->scope, $this->fixed];
        if (isset($this->scope[$name]) || isset(Parser::FUNCTIONS[$name])) {
            $this->problem("'$name' is already a name here: call the item something else", $line);
        }
        $this->scope[$name] = $shape;
        $this->fixed[$name] = 'is a row of {#each}';
    }

    public function leave(): void
    {
        [$this->scope, $this->fixed] = array_pop($this->outer);
    }

    private function read(): void
    {
        foreach ($this->block->fromServer as $name => $shape) {
            $this->scope[$name] = $shape;
            $this->fixed[$name] = 'comes from the server';
        }
        foreach ($this->block->state as $name => [$value, $shape]) {
            $found = $this->shape($value);
            if ($shape !== null) {
                $this->expect($shape, $found, "'$name'", $value->line);
            } elseif ($found->kind === 'null' || ($found->kind === 'list' && $found->item->kind === 'null')) {
                $this->problem("Say what '$name' holds: write state $name: [shape] = []", $value->line);
                $found = new Shape('any');
            }
            $this->scope[$name] = $shape ?? $found;
        }
        // Added after the state, whose first values cannot read them.
        foreach ($this->block->shared as $name => [$value, $shape]) {
            $this->expect($shape, $this->shape($value), "'$name'", $value->line);
        }
        foreach ($this->block->shared as $name => [, $shape]) {
            $this->scope[$name] = $shape;
        }
        foreach ($this->block->fetch as $name => [$address]) {
            if ($wrong = $this->unreadable($address)) {
                $this->problem("The address of '$name' cannot read '$wrong': use fromServer, state or shared values", $address->line);
                continue;
            }
            $found = $this->shape($address);
            if (!in_array($found->kind, ['text', 'null', 'any'], true)) {
                $this->problem("The address of '$name' is a text, not $found", $address->line);
            }
        }
        foreach ($this->block->fetch as $name => [, $shape]) {
            $this->scope[$name] = $shape;
            $this->fixed[$name] = 'is fetched';
        }
        foreach ($this->block->computed as $name => $value) {
            $this->scope[$name] = $this->shape($value);
            $this->fixed[$name] = 'is computed';
        }
        foreach ($this->block->actions as [$params, $statement]) {
            $outer = [$this->scope, $this->fixed];
            foreach ($params as $param) {
                $this->scope[$param] = new Shape('any');
                $this->fixed[$param] = 'is a parameter';
            }
            $this->statement($statement);
            [$this->scope, $this->fixed] = $outer;
        }
    }

    /** A computed or fetched name in an address: those are worked out after it. */
    private function unreadable(Node $node): ?string
    {
        $later = $this->block->computed + $this->block->fetch;
        if (in_array($node->type, ['name', 'loading', 'error'], true) && isset($later[$node->value])) {
            return $node->value;
        }
        foreach ($node->args as $arg) {
            if (($name = $this->unreadable($arg)) !== null) {
                return $name;
            }
        }

        return null;
    }

    private function statement(Node $statement): void
    {
        if ($statement->type === 'call' && $statement->value === 'retry') {
            [$one] = $statement->args + [null];
            if (count($statement->args) !== 1 || $one->type !== 'name' || !isset($this->block->fetch[$one->value])) {
                $this->problem('Write retry(prices), with the name of a fetch', $statement->line);
            }

            return;
        }
        if ($statement->type === 'call' && $statement->value === 'emit') {
            [$name, $value] = $statement->args + [null, null];
            if (count($statement->args) > 2 || $name?->type !== 'literal' || !is_string($name->value) || !preg_match('/^[a-z][A-Za-z]*$/', $name->value)) {
                $this->problem("Write emit('name') or emit('name', value), with the name as fixed text", $statement->line);
            } else {
                $sent = $value === null ? new Shape('null') : $this->shape($value);
                $this->emits[$name->value] = isset($this->emits[$name->value]) ? self::same($this->emits[$name->value], $sent) : $sent;
            }

            return;
        }
        if ($statement->type === 'call') {
            $action = $this->block->actions[$statement->value] ?? null;
            if ($action === null) {
                $this->problem("There is no action '{$statement->value}'" . $this->close($statement->value, array_keys($this->block->actions)), $statement->line);
            } elseif (count($action[0]) !== count($statement->args)) {
                $this->problem("{$statement->value} takes " . count($action[0]) . ' value(s)', $statement->line);
            }
            array_map($this->shape(...), $statement->args);

            return;
        }
        [$target, $value] = $statement->args;
        $name = $target->type === 'name' ? $target->value : $target->args[0]->value;
        if ($target->type !== 'name' && is_string($target->args[1]->value)) {
            $this->changed[$target->args[1]->value] = true;
        }
        // A field of a row or of a parameter can be changed, the name itself cannot.
        $inside = $target->type !== 'name' && in_array($this->fixed[$name] ?? null, ['is a parameter', 'is a row of {#each}'], true);
        if (isset($this->fixed[$name]) && !$inside) {
            $this->problem("'$name' {$this->fixed[$name]}, so it cannot be changed: change a state value", $statement->line);

            return;
        }
        if ($statement->value !== '=') {
            $value = new Node('op', $statement->value === '+=' ? 'add' : 'sub', [$target, $value], $statement->line);
        }
        $record = $this->scope[$name] ?? new Shape('any');
        if ($target->type !== 'name' && (!self::is($record, ['record']) || !is_string($target->args[1]->value))) {
            $this->problem("Only a field of a record, such as item.qty, can be changed: '$name' is {$record->kind}", $statement->line);

            return;
        }
        $before = count($this->problems);
        $holds = $this->shape($target);
        $found = $this->shape($value);
        if (count($this->problems) === $before) {
            $this->expect($holds, $found, "'$name'", $statement->line);
        }
    }

    private static function fits(Shape $to, Shape $from, bool $extra = false): bool
    {
        // "null" on either side: nothing is known yet, or nothing is there.
        if (array_intersect(['any', 'null'], [$to->kind, $from->kind])) {
            return true;
        }
        if ($to->kind !== $from->kind) {
            return false;
        }
        if ($to->kind === 'list') {
            return self::fits($to->item, $from->item, $extra);
        }
        if ($to->kind !== 'record') {
            return true;
        }
        if (array_diff_key($to->fields, $from->fields) || (!$extra && array_diff_key($from->fields, $to->fields))) {
            return false;
        }
        foreach ($to->fields as $name => $field) {
            if (!self::fits($field, $from->fields[$name], $extra)) {
                return false;
            }
        }

        return true;
    }

    private function expect(Shape $to, Shape $from, string $what, int $line): void
    {
        if (!self::fits($to, $from)) {
            $this->problem("$what holds a $to, not $from", $line);
        }
    }

    /** @param list<string> $kinds */
    private static function is(Shape $shape, array $kinds): bool
    {
        return in_array($shape->kind, [...$kinds, 'any', 'null'], true);
    }

    private function condition(Node $node): Shape
    {
        $shape = $this->shape($node);
        if (!self::is($shape, ['bool'])) {
            $name = self::written($node);
            $write = match ($shape->kind) {
                'number' => "$name > 0",
                'text' => "$name != ''",
                'list' => "length($name) > 0",
                default => "$name != null",
            };
            $this->problem("A condition must be true or false: write $write", $node->line);
        }

        return new Shape('bool');
    }

    /** The node as it was most likely written, for a message. */
    private static function written(Node $node): string
    {
        return match (true) {
            $node->type === 'name' => $node->value,
            $node->type === 'op' && $node->value === 'get' && $node->args[1]->type === 'literal' => self::written($node->args[0]) . ".{$node->args[1]->value}",
            default => 'the value',
        };
    }

    private static function same(Shape $a, Shape $b): Shape
    {
        return match (true) {
            $a->kind === 'null' => $b,
            $b->kind === 'null', (string) $a === (string) $b => $a,
            default => new Shape('any'),
        };
    }

    private function shape(Node $node): Shape
    {
        switch ($node->type) {
            case 'literal':
                return new Shape(match (true) {
                    is_float($node->value) => 'number',
                    is_string($node->value) => 'text',
                    is_bool($node->value) => 'bool',
                    default => 'null',
                });
            case 'name':
                if (isset($this->scope[$node->value])) {
                    return $this->scope[$node->value];
                }
                $this->problem(isset($this->block->shared[$node->value])
                    ? "'{$node->value}' is shared, which a first value cannot read: use computed"
                    : "There is no '{$node->value}'" . $this->close($node->value, array_keys($this->scope)), $node->line);

                return new Shape('any');
            case 'list':
                $item = new Shape('null');
                foreach ($node->args as $one) {
                    $item = self::same($item, $this->shape($one));
                }

                return new Shape('list', $item);
            case 'record':
                return new Shape('record', fields: array_combine($node->value, array_map($this->shape(...), $node->args)));
            case 'and':
            case 'or':
                array_map($this->condition(...), $node->args);

                return new Shape('bool');
            case 'coalesce':
                return self::same($this->shape($node->args[0]), $this->shape($node->args[1]));
            case 'cond':
                $this->condition($node->args[0]);

                return self::same($this->shape($node->args[1]), $this->shape($node->args[2]));
            case 'loading':
            case 'error':
                return new Shape('bool');
            case 'lambda':
                $this->problem('x => … stands only inside filter, map, find, some, every, sum or sort', $node->line);

                return new Shape('any');
            case 'op':
                return $this->operator($node);
            default:
                return $this->call($node);
        }
    }

    private function operator(Node $node): Shape
    {
        $name = $node->value;
        $any = new Shape('any');
        $number = new Shape('number');
        $text = new Shape('text');
        [$of, $part] = $node->args + [null, null];
        if ($name === 'get' && $of->type === 'name' && isset($this->block->fetch[$of->value])
            // A row by its place is fine, and so is a lambda parameter of the same name.
            && is_string($part->value) && $part->value !== 'length' && ($this->scope[$of->value] ?? null) === $this->block->fetch[$of->value][1] && !isset($this->block->fetch[$of->value][1]->fields[$part->value])) {
            $this->problem("'{$of->value}' is the data itself; there are {$of->value}.loading and {$of->value}.error", $node->line);

            return $any;
        }
        $operator = ['sub' => '-', 'mul' => '*', 'div' => '/', 'mod' => '%', 'neg' => '-'][$name] ?? null;
        if ($operator !== null) {
            foreach ($node->args as $arg) {
                $shape = $this->shape($arg);
                if (!self::is($shape, ['number'])) {
                    $this->problem("'$operator' needs numbers, not {$shape->kind}", $node->line);
                }
            }

            return $number;
        }
        if ($name === 'not') {
            return $this->condition($node->args[0]);
        }
        if ($name === 'get') {
            return $this->field($node);
        }
        // add, eq, lt and lte are left.
        [$a, $b] = array_map($this->shape(...), $node->args);
        if (!self::is($a, [$b->kind]) && !in_array($b->kind, ['any', 'null'], true)) {
            if ($name === 'add' && self::is($a, ['number', 'text']) && self::is($b, ['number', 'text'])) {
                return $text;
            }
            $this->problem(match ($name) {
                'add' => "Cannot add {$a->kind} and {$b->kind}",
                'eq' => "A {$a->kind} and a {$b->kind} are never equal",
                default => "Cannot compare {$a->kind} and {$b->kind}",
            }, $node->line);

            return $name === 'add' ? $any : new Shape('bool');
        }
        if ($name !== 'add') {
            return new Shape('bool');
        }
        if (!self::is($a, ['number', 'text']) || !self::is($b, ['number', 'text'])) {
            $this->problem("Cannot add {$a->kind} and {$b->kind}", $node->line);
        }

        return self::same($a, $b);
    }

    private function call(Node $node): Shape
    {
        $name = $node->value;
        $any = new Shape('any');
        if (!isset(Parser::FUNCTIONS[$name])) {
            $this->problem(isset($this->block->actions[$name])
                ? "'$name' is an action: it runs in an event, not in a value"
                : "There is no function '$name'" . $this->close($name, array_keys(Parser::FUNCTIONS)), $node->line);
            array_map($this->shape(...), $node->args);

            return $any;
        }
        [$least, $most] = Parser::FUNCTIONS[$name];
        if (count($node->args) < $least || count($node->args) > $most) {
            $this->problem("$name takes " . ($least === $most ? $least : "$least to $most") . ' value(s)', $node->line);

            return $any;
        }

        return $this->builtin($node);
    }

    private function builtin(Node $node): Shape
    {
        $name = $node->value;
        $args = $node->args;
        $any = new Shape('any');
        $number = new Shape('number');
        $text = new Shape('text');
        $need = function (Node $arg, array $kinds, ?Shape $shape = null) use ($name): Shape {
            $shape ??= $this->shape($arg);
            if (!self::is($shape, $kinds)) {
                $this->problem("$name needs " . implode(' or ', $kinds) . ", not {$shape->kind}", $arg->line);
            }

            return $shape;
        };

        if (in_array($name, ['filter', 'map', 'find', 'some', 'every', 'sum', 'sort'], true)) {
            $list = $need($args[0], ['list']);
            $item = $list->item ?? $any;
            $result = $item;
            if (isset($args[1])) {
                if ($args[1]->type !== 'lambda') {
                    $this->problem("$name needs a function: write x => …", $args[1]->line);

                    return $any;
                }
                $outer = [$this->scope, $this->fixed];
                $this->scope[$args[1]->value] = $item;
                $this->fixed[$args[1]->value] = 'is a parameter';
                $result = in_array($name, ['filter', 'find', 'some', 'every'], true) ? $this->condition($args[1]->args[0]) : $this->shape($args[1]->args[0]);
                [$this->scope, $this->fixed] = $outer;
            }
            if ($name === 'sum') {
                $need($args[1] ?? $args[0], ['number'], $result);
            }

            return match ($name) {
                'map' => new Shape('list', $result),
                'find' => $item,
                'some', 'every' => new Shape('bool'),
                'sum' => $number,
                default => new Shape('list', $item),
            };
        }
        $shapes = array_map($this->shape(...), $args);
        switch ($name) {
            case 'length':
                $need($args[0], ['list', 'text'], $shapes[0]);

                return $number;
            case 'slice':
                return $need($args[0], ['list', 'text'], $shapes[0]);
            case 'includes':
                $need($args[0], ['list', 'text'], $shapes[0]);

                return new Shape('bool');
            case 'join':
                $need($args[0], ['list'], $shapes[0]);
                $need($args[0], ['number', 'text'], $shapes[0]->item ?? $any);
                $need($args[1], ['number', 'text'], $shapes[1]);

                return $text;
            case 'toLowerCase':
            case 'toUpperCase':
            case 'trim':
                $need($args[0], ['text'], $shapes[0]);

                return $text;
            case 'round':
            case 'floor':
            case 'min':
            case 'max':
                foreach ($args as $i => $arg) {
                    $shape = count($args) === 1 && ($name === 'min' || $name === 'max') && $shapes[0]->kind === 'list' ? $shapes[0]->item : $shapes[$i];
                    $need($arg, ['number'], $shape);
                }

                return $number;
            case 'formatMoney':
            case 'formatNumber':
                $need($args[0], ['number'], $shapes[0]);
                $need($args[1], [$name === 'formatMoney' ? 'text' : 'number'], $shapes[1]);

                return $text;
            default: // addItem, removeItem, updateItem
                $list = $need($args[0], ['list'], $shapes[0]);
                if ($list->kind !== 'list') {
                    return $any;
                }
                $item = $list->item->kind === 'null' ? $shapes[1] : $list->item;
                $this->expect($item, $shapes[1], 'The list', $node->line);
                if ($name === 'updateItem' && $item->kind === 'record' && $shapes[2]->kind === 'record') {
                    foreach ($shapes[2]->fields as $field => $shape) {
                        isset($item->fields[$field])
                            ? $this->expect($item->fields[$field], $shape, "'$field'", $node->line)
                            : $this->problem("The items have no field $field", $node->line);
                    }
                }

                return new Shape('list', $item);
        }
    }

    private function field(Node $node): Shape
    {
        [$of, $key] = $node->args;
        $shape = $this->shape($of);
        $kind = $this->shape($key);
        if (!self::is($kind, ['number', 'text'])) {
            $this->problem("A key is a number or text, not {$kind->kind}", $node->line);
        }
        $name = $key->type === 'literal' ? $key->value : null;
        if ($shape->kind === 'record' && is_string($name)) {
            if (isset($shape->fields[$name])) {
                return $shape->fields[$name];
            }
            $this->problem("There is no field $name; it has " . implode(', ', array_keys($shape->fields)), $node->line);
        } elseif (in_array($shape->kind, ['list', 'text'], true)) {
            if ($name === 'length') {
                return new Shape('number');
            }
            if (is_string($name)) {
                $this->problem("A {$shape->kind} has no field $name", $node->line);
            }

            return $shape->item ?? $shape;
        } elseif (!self::is($shape, ['record'])) {
            $this->problem("A {$shape->kind} has no fields", $node->line);
        }

        return new Shape('any');
    }

    /** @param list<string> $names */
    private function close(string $name, array $names): string
    {
        usort($names, fn ($a, $b) => levenshtein($name, $a) <=> levenshtein($name, $b));

        return $names && levenshtein($name, $names[0]) <= 2 ? ": did you mean '{$names[0]}'?" : '';
    }

    private function problem(string $message, int $line): void
    {
        $this->problems[] = new Diagnostic(Code::LiveType->value, $this->file, $line, $message, Code::LiveType->fix());
    }
}
