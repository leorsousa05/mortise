<?php
namespace Mortise\Compiler\Node;

/** `{code}`, or `{@html code}` when raw. */
final class Expr
{
    public function __construct(public string $code, public bool $raw, public int $line) {}
}
