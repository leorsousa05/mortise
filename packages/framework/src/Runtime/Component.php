<?php
namespace Mortise\Runtime;

use Mortise\Live\Ops;
use Mortise\Live\Render;

/** Base of every compiled .mor class. Its own members start with "__" so user code cannot clash. */
abstract class Component
{
    public const LAYOUT = 'main';
    public const DYNAMIC = false;
    public const CSS = '';
    /** URL of the browser module, when the file has <Client>. */
    public const ISLAND = '';
    /** Classes of the live components inside, at any depth. */
    public const NESTED = [];
    /** The state of a live component, from one render or event to the next. */
    public array $__live = [];
    /** @var array<string, self> live components inside, by place and row keys, in the order printed */
    public array $__children = [];
    /** @var array<string, self> those of the render before */
    protected array $__before = [];
    /** @var array<string, string> what a live component printed once, such as a plain component inside it */
    public array $__once = [];
    /** @var array<string, array{mixed, mixed, bool, bool, \Mortise\Live\Shape}> address, value, loading, error and shape of each fetch */
    public array $__fetches = [];
    /** What the parent last passed. */
    public array $__given = [];
    /** Which of its parent's components this one is; null for one a page or plain component holds. */
    public ?int $__place = null;
    /** @var list<array{string, mixed}> what emit() sent, for the parent */
    public array $__told = [];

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

    /** A live component inside a live one: made once for its place, then handed what changed. */
    protected function __nested(int $id, array $keys, string $class, array $live, bool $server): string
    {
        $place = implode("\0", [$id, ...$keys]);
        $child = $this->__before[$place] ?? null;
        if ($new = $child === null) {
            $child = new $class($server ? Render::php($live) : [], Render::copy($live));
            [$child->__place, $child->__given] = [$id, Render::copy($live)];
        }
        foreach ($live as $name => $value) {
            if (!Ops::eq($value, $child->__given[$name])) {
                $child->__given[$name] = Render::copy($value);
                $child->__live[$name] = Render::copy($value);
            }
        }
        $this->__children[$place] = $child;

        return $this->__renderer->live($child, $new);
    }

    /** The page's value of a shared name, which this one starts when nothing did. */
    protected function __shared(string $name, mixed $first): mixed
    {
        return $this->__renderer->shared($name, $first);
    }

    protected function __share(string $name, mixed $value): void
    {
        $this->__renderer->share($name, $value);
    }

    /** A new address starts over; the page itself never asks, so it shows the loading view. */
    protected function __fetched(string $name, mixed $address, \Mortise\Live\Shape $shape): array
    {
        if (($this->__fetches[$name][0] ?? false) !== $address) {
            $this->__fetches[$name] = [$address, null, $address !== null, false, $shape];
        }

        return array_slice($this->__fetches[$name], 1, 3);
    }

    protected function __retry(string $name): void
    {
        unset($this->__fetches[$name]);
    }

    protected function __emit(string $name, mixed $value = null): void
    {
        $this->__told[] = [$name, Render::copy($value)];
    }

    public function __clone(): void
    {
        $this->__live = Render::copy($this->__live);
        $this->__given = Render::copy($this->__given);
        $this->__fetches = Render::copy($this->__fetches);
        $this->__children = array_map(fn (self $child) => clone $child, $this->__children);
        $this->__before = [];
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
        // A parent's module starts the one inside; only what the parent did not pass has to be sent.
        if ($this->__place !== null) {
            $data = array_diff_key($data, $this->__given);

            return Escape::attr('data-live', (string) $this->__place)
                . ($data ? Escape::attr('data-props', self::__json($data)) : '');
        }

        return Escape::attr('data-island', static::ISLAND)
            . Escape::attr('data-when', $this->__when)
            . Escape::attr('data-props', self::__json($data));
    }

    private static function __json(array $data): string
    {
        return json_encode((object) $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
