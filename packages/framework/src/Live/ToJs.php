<?php
namespace Mortise\Live;

/** The tree as JavaScript, with the same names as ToPhp. */
final class ToJs
{
    public static function expression(Node $node, string $language = 'en'): string
    {
        $args = array_map(fn (Node $n) => self::expression($n, $language), $node->args);

        return match ($node->type) {
            'literal' => self::literal($node->value),
            'name' => "l_{$node->value}",
            'list' => '[' . implode(', ', $args) . ']',
            // Computed keys: "__proto__" is then only a key.
            'record' => '({' . implode(', ', array_map(fn ($key, $value) => '[' . self::literal((string) $key) . "]: $value", $node->value, $args)) . '})',
            'and' => "(($args[0]) === true && ($args[1]) === true)",
            'or' => "(($args[0]) === true || ($args[1]) === true)",
            'loading', 'error' => "{$node->type}_{$node->value}",
            'coalesce' => "(($args[0]) ?? ($args[1]))",
            'cond' => "(($args[0]) === true ? ($args[1]) : ($args[2]))",
            'lambda' => "(l_{$node->value}) => $args[0]",
            'call', 'op' => "ops.{$node->value}(" . implode(', ', [...$args, ...(str_starts_with($node->value, 'format') ? [self::literal($language)] : [])]) . ')',
        };
    }

    /** @param list<Node> $statements */
    public static function statements(array $statements, string $language = 'en'): string
    {
        $code = '';
        foreach ($statements as $statement) {
            if ($statement->type === 'call' && $statement->value === 'retry') {
                $of = ($statement->args[0] ?? null)?->value;
                $code .= "ask_$of(); ";
                continue;
            }
            if ($statement->type === 'call') {
                $args = array_map(fn (Node $n) => self::expression($n, $language), $statement->args);
                if ($statement->value === 'emit') {
                    $code .= 'context.emit(' . implode(', ', $args) . '); ';
                    continue;
                }
                $code .= "a_{$statement->value}(" . implode(', ', $args) . '); ';
                continue;
            }
            [$target, $value] = $statement->args;
            if ($statement->value !== '=') {
                $value = new Node('op', $statement->value === '+=' ? 'add' : 'sub', [$target, $value], $statement->line);
            }
            $value = self::expression($value, $language);
            $code .= $target->type === 'name'
                ? "l_{$target->value} = $value; "
                : 'ops.set(' . self::expression($target->args[0], $language) . ', ' . self::literal($target->args[1]->value) . ", $value); ";
        }

        return $code;
    }

    private static function literal(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
