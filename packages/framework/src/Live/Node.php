<?php
namespace Mortise\Live;

/**
 * One piece of a live expression. Types: literal, name, list, record (value: keys), call (value: function or action),
 * op (value: what an operator or "." does, which nobody can write as a call),
 * and, or, coalesce, cond, lambda (value: parameter), assign (value: =, += or -=; args: target, value).
 */
final class Node
{
    /** @param list<Node> $args */
    public function __construct(
        public readonly string $type,
        public readonly mixed $value = null,
        public readonly array $args = [],
        public readonly int $line = 1,
    ) {}
}
