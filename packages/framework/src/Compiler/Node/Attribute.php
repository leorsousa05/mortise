<?php
namespace Mortise\Compiler\Node;

final class Attribute
{
    /** @param null|Expr|list<string|Expr> $value null: bare; Expr: ={..}; list: quoted */
    public function __construct(public string $name, public null|Expr|array $value, public int $line) {}
}
