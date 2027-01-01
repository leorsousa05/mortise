<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

/** Every component by tag name, with the props it declares. Built before anything is compiled. */
final class ComponentMap
{
    /** @var array<string, array{class: string, name: string, file: string, props: array<string, Declaration>, slots: list<string>, island: bool}> by lower-cased name */
    private array $components = [];

    /** @var array<string, array|true> what each live file compiles to; true while it is being compiled */
    public array $live = [];
    /** @var array<string, array{string, string}> each shared value as first declared, and where */
    public array $shared = [];

    public function __construct(private readonly string $prefix = 'Mortise_') {}

    public function add(string $name, string $file, string $source): void
    {
        // "Image" is built in.
        if (!preg_match('/^[A-Z]\w*$/', $name) || strcasecmp($name, 'Image') === 0 || isset($this->components[strtolower($name)])) {
            throw CompileError::at(Code::ReservedName, $file, 1, "Component name '$name' is not PascalCase or is taken");
        }
        if (in_array(strtolower($name), ['server', 'live', 'client'], true)) {
            throw CompileError::at(Code::ReservedName, $file, 1, "Component name '$name' is a block name");
        }
        $blocks = BlockSplitter::split($source, $file);
        $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
        $props = [];
        foreach ($server->props as $prop) {
            $props[$prop->name] = $prop;
        }
        // shortcut: skips comments by text, so "<!--" in an attribute hides later slots from callers; walk the MarkupParser tree if that happens.
        preg_match_all('~<!--.*?-->(*SKIP)(*F)|<slot(?:\s+name\s*=\s*["\']([^"\']*)["\'])?\s*/?>~s', $blocks->markup, $found);
        $slots = array_map(fn ($slot) => $slot === '' ? 'default' : $slot, $found[1]);
        $this->components[strtolower($name)] = [
            'class' => $this->className($name), 'name' => $name, 'file' => $file, 'props' => $props, 'slots' => $slots, 'island' => $blocks->client !== null || $blocks->live !== null,
            'source' => $source, 'server' => $server->state !== [] || $server->methods !== [],
        ];
    }

    /** @return list<array{class: string, name: string, file: string, props: array<string, Declaration>, slots: list<string>, island: bool}> */
    public function all(): array
    {
        return array_values($this->components);
    }

    public function className(string $name): string
    {
        return "{$this->prefix}C_$name";
    }

    /** @return ?array{class: string, name: string, file: string, props: array<string, Declaration>, slots: list<string>, island: bool} */
    public function get(string $name): ?array
    {
        $component = $this->components[strtolower($name)] ?? null;

        return $component && $component['name'] === $name ? $component : null;
    }
}
