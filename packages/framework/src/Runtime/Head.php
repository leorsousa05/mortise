<?php
namespace Mortise\Runtime;

/** What goes into <head>. A page beats a component, and a component beats the layout. */
final class Head
{
    public const LAYOUT = 0;
    public const COMPONENT = 1;
    public const PAGE = 2;

    /** Rank of whoever is calling now. */
    public int $rank = self::COMPONENT;

    /** @var array<string, array{int, string}> rank and tag, by what may appear once */
    private array $tags = [];
    /** @var list<string> */
    private array $data = [];
    /** @var array<string, array{int, string}> rank and CSS, by component class */
    private array $styles = [];

    public function title(string $title): void
    {
        $this->set('title', '<title>' . Escape::text($title) . '</title>');
    }

    public function description(string $description): void
    {
        $this->meta('description', $description);
    }

    public function meta(string $name, string $content): void
    {
        // Open Graph vocabularies use "property" where every other meta tag uses "name".
        $key = preg_match('/^(og|article|book|music|product|profile|video):/', $name) ? 'property' : 'name';
        $this->set("meta:$name", '<meta' . Escape::attr($key, $name) . Escape::attr('content', $content) . '>');
    }

    public function canonical(string $url): void
    {
        $this->set('canonical', '<link rel="canonical"' . Escape::url('href', $url) . '>');
    }

    public function link(string $rel, string $href): void
    {
        if (strcasecmp($rel, 'canonical') === 0) {
            $this->canonical($href);

            return;
        }
        // As in markup: what loads CSS or script must not be able to point somewhere else.
        if (preg_match('/stylesheet|preload/i', $rel) && !preg_match('~^/(?![/\\\\])[^\x00-\x20]*$~', $href)) {
            throw new \InvalidArgumentException("head link '$rel' needs a path starting with /; put other hosts in the layout markup");
        }
        $this->set("link:$rel:$href", '<link' . Escape::attr('rel', $rel) . Escape::url('href', $href) . '>');
    }

    public function jsonLd(array $data): void
    {
        // HEX_TAG keeps "</script>" inside a value from ending the element.
        $this->data[] = '<script type="application/ld+json">'
            . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            . '</script>';
    }

    /** For the renderer. CSS that the compiler has checked, once per component. */
    public function __style(string $component, string $css, int $rank): void
    {
        if ($css !== '') {
            $this->styles[$component] ??= [$rank, $css];
        }
    }

    /** For the renderer: the island runtime, added only when a page has an island. */
    public function __script(string $url): void
    {
        $this->set("script:$url", '<script type="module"' . Escape::attr('src', $url) . '></script>');
    }

    public function render(): string
    {
        // Layout, then components, then page: between equal selectors the more specific place wins.
        $styles = $this->styles;
        uasort($styles, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $css = implode('', array_column($styles, 1));

        return implode('', array_column($this->tags, 1))
            . ($css === '' ? '' : "<style>$css</style>")
            . implode('', $this->data);
    }

    private function set(string $key, string $tag): void
    {
        if (!isset($this->tags[$key]) || $this->rank >= $this->tags[$key][0]) {
            $this->tags[$key] = [$this->rank, $tag];
        }
    }
}
