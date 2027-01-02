<?php
namespace Mortise\Live;

/** The tree as PHP. Values of the component are $l_name and actions $a_name, so no name can clash. */
final class ToPhp
{
    private const OPS = '\\' . Ops::class . '::';

    public static function expression(Node $node, string $language = 'en'): string
    {
        $of = static fn (Node $n) => self::expression($n, $language);
        $args = array_map($of, $node->args);

        return match ($node->type) {
            'literal' => var_export($node->value, true),
            'name' => "\$l_{$node->value}",
            'list' => '[' . implode(', ', $args) . ']',
            'record' => '(object) [' . implode(', ', array_map(fn ($key, $value) => var_export($key, true) . " => $value", $node->value, $args)) . ']',
            'and' => "(($args[0]) === true && ($args[1]) === true)",
            'or' => "(($args[0]) === true || ($args[1]) === true)",
            'loading', 'error' => "\${$node->type}_{$node->value}",
            'coalesce' => "(($args[0]) ?? ($args[1]))",
            'cond' => "(($args[0]) === true ? ($args[1]) : ($args[2]))",
            'lambda' => "fn(\$l_{$node->value}) => $args[0]",
            'call', 'op' => self::OPS . $node->value . '(' . implode(', ', [...$args, ...(str_starts_with($node->value, 'format') ? [var_export($language, true)] : [])]) . ')',
        };
    }

    /** @param list<Node> $statements */
    public static function statements(array $statements, string $language = 'en'): string
    {
        $code = '';
        foreach ($statements as $statement) {
            if ($statement->type === 'call' && $statement->value === 'retry') {
                $of = ($statement->args[0] ?? null)?->value;
                $code .= "\$this->__retry('$of'); ";
                continue;
            }
            if ($statement->type === 'call') {
                $args = array_map(fn (Node $n) => self::expression($n, $language), $statement->args);
                if ($statement->value === 'emit') {
                    $code .= '$this->__emit(' . implode(', ', $args) . '); ';
                    continue;
                }
                $code .= "\$a_{$statement->value}(" . implode(', ', $args) . '); ';
                continue;
            }
            [$target, $value] = $statement->args;
            if ($statement->value !== '=') {
                $value = new Node('op', $statement->value === '+=' ? 'add' : 'sub', [$target, $value], $statement->line);
            }
            $value = self::expression($value, $language);
            $code .= $target->type === 'name'
                ? "\$l_{$target->value} = $value; "
                : self::OPS . 'set(' . self::expression($target->args[0], $language) . ', ' . var_export($target->args[1]->value, true) . ", $value); ";
        }

        return $code;
    }
}
