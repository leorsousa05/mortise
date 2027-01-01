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
}
