<?php
namespace Mortise\Live;

/** What a <Live> block declares, each group in source order. */
final class LiveBlock
{
    /** @var array<string, Shape> */
    public array $fromServer = [];
    /** @var array<string, array{Node, Shape}> one value for the page: its first value and its shape */
    public array $shared = [];
    /** @var array<string, true> the shared values that the browser keeps between visits */
    public array $saved = [];
    /** @var array<string, array{Node, ?Shape}> first value and declared shape */
    public array $state = [];
    /** @var array<string, Node> */
    public array $computed = [];
    /** @var array<string, array{list<string>, Node}> parameters and what it changes */
    public array $actions = [];
    /** @var array<string, array{Node, Shape}> the address of each fetch and what the file holds */
    public array $fetch = [];

    /** "prices.loading" and "prices.error" of a fetch become values of their own. */
    public function read(Node $node, array $locals = []): Node
    {
        [$of, $part] = $node->args + [null, null];
        if ($node->type === 'op' && $node->value === 'get' && $of->type === 'name' && isset($this->fetch[$of->value])
            && !isset($locals[$of->value]) && in_array($part->value, ['loading', 'error'], true)) {
            return new Node($part->value, $of->value, line: $node->line);
        }
        if ($node->type === 'lambda') {
            $locals[$node->value] = true;
        }
        $args = [];
        foreach ($node->args as $i => $arg) {
            // What is assigned to stays as written, and is refused as a fetched name.
            $args[] = $node->type === 'assign' && $i === 0 ? $arg : $this->read($arg, $locals);
        }

        return new Node($node->type, $node->value, $args, $node->line);
    }
}
