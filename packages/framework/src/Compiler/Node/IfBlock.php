<?php
namespace Mortise\Compiler\Node;

final class IfBlock
{
    /** @param list<array{?string, array, int}> $branches condition (null for else), children, line */
    public function __construct(public array $branches, public int $line) {}
}
