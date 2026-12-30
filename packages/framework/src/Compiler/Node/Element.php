<?php
namespace Mortise\Compiler\Node;

/** An HTML element, or a component when the tag starts with a capital. */
final class Element
{
    /** @param list<Attribute> $attributes */
    public function __construct(public string $tag, public array $attributes, public array $children, public int $line) {}
}
