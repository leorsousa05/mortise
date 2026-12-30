<?php
namespace Mortise\Compiler\Node;

final class IfBlock
{
    /** @param list<array{?string, array}> $branches condition (null for else) and children */
    public function __construct(public array $branches, public int $line) {}
}
