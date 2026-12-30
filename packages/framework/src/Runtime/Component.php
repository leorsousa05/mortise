<?php
namespace Mortise\Runtime;

/** Base of every compiled .mor class. Its own members start with "__" so user code cannot clash. */
abstract class Component
{
    public const LAYOUT = 'main';
    public const DYNAMIC = false;
    public const CSS = '';

    public array $__errors = [];
    public array $__old = [];
    private Renderer $__renderer;
    /** @var array<string, \Closure> */
    private array $__slots = [];

    abstract public function __render(): void;

    public function __attach(Renderer $renderer, array $slots): void
    {
        $this->__renderer = $renderer;
        $this->__slots = $slots;
    }

    protected function __child(string $class, array $props, array $slots): string
    {
        return $this->__renderer->component($class, $props, $slots);
    }

    /** Prints what the caller put in the slot; false when it put nothing there. */
    protected function __slot(string $name): bool
    {
        if (!isset($this->__slots[$name])) {
            return false;
        }
        ($this->__slots[$name])();

        return true;
    }
}
