<?php
namespace Mortise\Runtime;

use Mortise\Live\Render;

/** Runs one request: props, load(), head(), render; the page first, then the layout around it. */
final class Renderer
{
    public readonly Images $images;
    private Head $head;
    private bool $island = false;
    /** @var array<string, mixed> the shared values of live components */
    private array $shared = [];

    public function shared(string $name, mixed $first): mixed
    {
        if (!array_key_exists($name, $this->shared)) {
            $this->shared[$name] = $first;
        }

        return Render::copy($this->shared[$name]);
    }

    public function share(string $name, mixed $value): void
    {
        $this->shared[$name] = Render::copy($value);
    }

    /**
     * @param array<string, array{width: ?int, height: ?int, variants: array<int, string>}> $images from the build
     * @param array<string, string> $modules address of each shared script, by the name it is imported as
     */
    public function __construct(?array $images = [], private readonly array $site = [], private readonly ?\Closure $log = null, private readonly array $modules = [])
    {
        $this->images = new Images($images);
        $this->head = new Head($site, $this->images, $log);
    }

    /**
     * @param class-string<Component> $page
     * @param ?\Closure(Component): void $afterLoad where a form is submitted: after load(), before head()
     */
    public function page(string $page, ?string $layout = null, array $props = [], ?\Closure $afterLoad = null, ?string $path = null, array $parents = []): string
    {
        $this->head = new Head($this->site, $this->images, $this->log);
        // Another page starts them again.
        $this->shared = [];
        $instance = new $page($props);
        $html = $this->run($instance, [], Head::PAGE, $afterLoad);

        if ($layout !== null) {
            $layoutProps = method_exists($instance, 'layoutProps') ? $instance->layoutProps() : [];
            $html = $this->run(new $layout($layoutProps), ['default' => function () use ($html) {
                echo $html;
            }], Head::LAYOUT);
        }

        $tags = $this->head->render($path, $parents, $html);
        if ($tags === '') {
            return $html;
        }
        // Printed values are escaped, so the first </head> is the template's own.
        $at = stripos($html, '</head>');
        if ($at === false) {
            throw new \LogicException('The layout has no </head> to put the head tags before');
        }

        return $this->importMap(substr_replace($html, $tags, $at, 0));
    }

    /** A browser ignores a map that comes after a module started loading, so it goes before the first script. */
    private function importMap(string $html): string
    {
        if (!$this->island || !$this->modules
            || !preg_match('~(?:<!--.*?-->|<(style|template)\b.*?</\1\s*>)(*SKIP)(*F)|<(?:script\b|link\b[^>]*\bmodulepreload\b|/head>)~is', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $map = json_encode(['imports' => $this->modules], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return substr_replace($html, "<script type=\"importmap\">$map</script>", $m[0][1], 0);
    }

    public function component(string $class, array $props, array $slots, string $when = 'visible'): string
    {
        $component = new $class($props);
        $component->__when = $when;

        return $this->run($component, $slots, Head::COMPONENT);
    }

    /** One inside a live component, which keeps it: load() and head() run only when it is new. */
    public function live(Component $child, bool $new): string
    {
        return $this->run($child, [], Head::COMPONENT, start: $new);
    }

    private function run(Component $component, array $slots, int $rank, ?\Closure $afterLoad = null, bool $start = true): string
    {
        $component->__attach($this, $slots);
        // Only what renders sends its CSS.
        // A live component inside may only appear later, in the browser.
        foreach ([$component::class, ...$component::NESTED] as $class) {
            $this->head->__style($class, $class::CSS, $rank);
        }
        if ($component::ISLAND !== '') {
            $this->head->__script(Islands::runtimeUrl());
            $this->island = true;
        }
        if ($start && method_exists($component, 'load')) {
            $component->load();
        }
        if ($afterLoad !== null) {
            $afterLoad($component);
        }
        if ($start && method_exists($component, 'head')) {
            $this->head->rank = $rank;
            $component->head($this->head);
        }

        ob_start();
        try {
            $component->__render();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return ob_get_clean();
    }
}
