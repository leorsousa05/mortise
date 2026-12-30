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

    /** @var array<string, array{int, string, string}> rank, tag and value, by what may appear once */
    private array $tags = [];
    /** @var list<string> hand-written JSON-LD */
    private array $data = [];
    /** @var array<string, true> the @type of each of those */
    private array $written = [];
    /** @var array<string, array{int, array}> rank and JSON-LD from helpers and automatic values, by @type */
    private array $blocks = [];
    /** @var array<string, array{int, string}> rank and CSS, by component class */
    private array $styles = [];

    /**
     * @param array{url?: string, name?: ?string, image?: ?string} $site from config/site.php
     * @param ?\Closure $log where wrong input goes on a live page; null: it is thrown
     */
    public function __construct(
        private readonly array $site = [],
        private readonly Images $images = new Images(),
        private readonly ?\Closure $log = null,
    ) {
    }

    public function title(string $title): void
    {
        $this->set('title', '<title>' . Escape::text($title) . '</title>', $title);
    }

    public function description(string $description): void
    {
        $this->meta('description', $description);
    }

    public function meta(string $name, string $content): void
    {
        $name = strtolower($name);
        if ($name === 'og:image') {
            $this->fact(fn () => $this->tag($name, $this->picture($content)));

            return;
        }
        $this->tag($name, $content);
    }

    private function tag(string $name, string $content): void
    {
        // Open Graph vocabularies use "property" where every other meta tag uses "name".
        $key = preg_match('/^(og|article|book|music|product|profile|video):/', $name) ? 'property' : 'name';
        $this->set("meta:$name", '<meta' . Escape::attr($key, $name) . Escape::attr('content', $content) . '>', $content);
    }

    public function canonical(string $url): void
    {
        // An empty value from missing data must not replace the page's own address.
        if (trim($url) === '') {
            return;
        }
        if (preg_match('~^/(?![/\\\\])~', $url)) {
            $url = ($this->site['url'] ?? '') . $url;
        }
        $this->set('canonical', '<link rel="canonical"' . Escape::url('href', $url) . '>', Escape::safeUrl($url) ? $url : '');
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
        // Encoded now, so that a value that cannot be is reported at the line that passed it.
        $this->data[] = self::script($data);
        foreach (Schema::nodes($data) as $node) {
            foreach ((array) ($node['@type'] ?? []) as $type) {
                is_string($type) && $this->written[$type] = true;
            }
        }
    }

    /** The way to this page as [name => path], in place of the one made from its address. */
    public function breadcrumbs(mixed $trail): void
    {
        $this->fact(fn () => $this->trail(Schema::trail($trail)));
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

    /**
     * @param ?string $path the decoded path of the page; null: nothing is added by itself
     * @param list<string> $parents decoded paths of the pages above it, from "/" down
     */
    public function render(?string $path = null, array $parents = []): string
    {
        if ($path !== null) {
            $this->automatic($path, $parents);
        }

        // Layout, then components, then page: between equal selectors the more specific place wins.
        $styles = $this->styles;
        uasort($styles, fn (array $a, array $b) => $a[0] <=> $b[0]);
        $css = implode('', array_column($styles, 1));

        return implode('', array_column($this->tags, 1))
            . ($css === '' ? '' : "<style>$css</style>")
            . implode('', array_map(
                fn (array $block) => self::script($block[1]),
                // A hand-written entry of a type replaces the one made here.
                array_diff_key($this->blocks, $this->written),
            ))
            . implode('', $this->data);
    }

    /** Whether a robots value keeps the page out of search. */
    public static function hidden(string $robots): bool
    {
        // Whole words of the list: "max-image-preview:none" hides nothing.
        return (bool) preg_match('/(^|,)\s*(noindex|none)\s*(,|$)/i', $robots);
    }

    /** What every indexed page gets, ranked below anything a page, component or layout set. */
    private function automatic(string $path, array $parents): void
    {
        $url = $this->site['url'] ?? '';
        if ($url === '' || self::hidden($this->tags['meta:robots'][2] ?? '')) {
            return;
        }
        $this->rank = -1;
        $this->canonical($url . Escape::path($path));
        foreach ([
            'og:title' => $this->tags['title'][2] ?? null,
            'og:description' => $this->tags['meta:description'][2] ?? null,
            'og:url' => $this->tags['canonical'][2] ?: null,
            'og:type' => 'website',
            'og:site_name' => $this->site['name'] ?? null,
        ] as $name => $content) {
            if ($content !== null) {
                $this->tag($name, $content);
            }
        }
        if (isset($this->site['image'])) {
            $this->meta('og:image', $this->site['image']);
        }
        $this->tag('twitter:card', isset($this->tags['meta:og:image']) ? 'summary_large_image' : 'summary');

        $name = $this->site['name'] ?? null;
        if ($path === '/') {
            if ($name !== null) {
                $site = ['name' => $name, 'url' => "$url/"];
                $this->block('WebSite', $site + array_filter(['inLanguage' => $this->site['language'] ?? null]));
                $this->block('Organization', $site);
            }

            return;
        }
        $steps = $name === null ? [] : [[$name, '/']];
        foreach ([...array_diff($parents, ['/']), $path] as $step) {
            $segment = substr($step, strrpos($step, '/') + 1);
            $steps[] = [ucfirst(str_replace(['-', '_'], ' ', $segment)), $step];
        }
        // This page is called what its title says; the others are not rendered now.
        $steps[count($steps) - 1][0] = ($this->tags['title'][2] ?? '') ?: end($steps)[0];
        if (count($steps) > 1) {
            $this->trail($steps);
        }
    }

    /** @param list<array{string, string}> $steps */
    private function trail(array $steps): void
    {
        $items = [];
        foreach ($steps as $i => [$name, $path]) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => ($this->site['url'] ?? '') . Escape::path($path)];
        }
        $this->block('BreadcrumbList', ['itemListElement' => $items]);
    }

    private function block(string $type, array $data): void
    {
        if (!isset($this->blocks[$type]) || $this->rank >= $this->blocks[$type][0]) {
            $this->blocks[$type] = [$this->rank, ['@context' => 'https://schema.org', '@type' => $type] + $data];
        }
    }

    private static function script(array $data): string
    {
        // HEX_TAG keeps "</script>" inside a value from ending the element.
        return '<script type="application/ld+json">'
            . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            . '</script>';
    }

    /** A full address as it is, or the full address of a picture in public/. */
    private function picture(mixed $value): string
    {
        if (is_string($value)) {
            if (preg_match('~^https?://[^/\s]~i', $value)) {
                return $value;
            }
            if (str_starts_with($value, '/') && !str_starts_with($value, '//') && $this->images->has($value)) {
                return ($this->site['url'] ?? '') . Escape::path($value);
            }
        }
        // Encoded, because the value can come from a visitor and this message goes to the log.
        throw new BadFact('og:image ' . json_encode(is_string($value) ? substr($value, 0, 200) : $value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES)
            . ' is neither a picture that was in public/ at build time (write it like /share.jpg) nor a full https:// address');
    }

    /** Wrong data must not take a live page down: the one tag is left out. */
    private function fact(\Closure $set): void
    {
        try {
            $set();
        } catch (BadFact $e) {
            if ($this->log === null) {
                throw $e;
            }
            ($this->log)($e);
        }
    }

    private function set(string $key, string $tag, string $value = ''): void
    {
        if (!isset($this->tags[$key]) || $this->rank >= $this->tags[$key][0]) {
            $this->tags[$key] = [$this->rank, $tag, $value];
        }
    }
}
