<?php
namespace Mortise\Runtime;

/** Base of every compiled .mor class. Its own members start with "__" so user code cannot clash. */
abstract class Component
{
    public const LAYOUT = 'main';
    public const DYNAMIC = false;
    public const CSS = '';
    /** URL of the browser module, when the file has <Client>. */
    public const ISLAND = '';

    public array $__errors = [];
    public array $__old = [];
    public string $__when = 'visible';
    private Renderer $__renderer;
    /** @var array<string, \Closure> */
    private array $__slots = [];

    abstract public function __render(): void;

    public function __attach(Renderer $renderer, array $slots): void
    {
        $this->__renderer = $renderer;
        $this->__slots = $slots;
    }

    protected function __child(string $class, array $props, array $slots, string $when): string
    {
        return $this->__renderer->component($class, $props, $slots, $when);
    }

    protected function __image(string $src, string $alt, string $sizes = '100vw', ?string $class = null, string $loading = 'lazy'): string
    {
        return $this->__renderer->images->tag($src, $alt, $sizes, $class, $loading);
    }

    /** Attributes of an island's root. Only what clientData() returns reaches the browser. */
    protected function __island(?array $data = null): string
    {
        // A live component gives what its fromServer names; an island, what clientData() returns.
        $data ??= method_exists($this, 'clientData') ? $this->clientData() : [];
        $json = json_encode((object) $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return Escape::attr('data-island', static::ISLAND)
            . Escape::attr('data-when', $this->__when)
            . Escape::attr('data-props', $json);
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
