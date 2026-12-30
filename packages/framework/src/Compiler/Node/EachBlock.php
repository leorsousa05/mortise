<?php
namespace Mortise\Compiler\Node;

final class EachBlock
{
    public function __construct(public string $items, public ?string $key, public string $value, public array $children, public int $line) {}
}
