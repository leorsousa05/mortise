<?php
namespace Mortise\Runtime;

/** Prints <Image> from what the build recorded about each file in public/. */
final class Images
{
    /** @param array<string, array{width: ?int, height: ?int, variants: array<int, string>}> $images by public URL */
    /** @param ?array $images null: any address prints, without a size */
    public function __construct(private readonly ?array $images = []) {}

    public function has(string $src): bool
    {
        return isset($this->images[$src]);
    }

    public function tag(string $src, string $alt, string $sizes, ?string $class, string $loading): string
    {
        if ($this->images === null) {
            return Escape::attr('src', $src) . Escape::attr('alt', $alt) . Escape::attr('class', $class);
        }
        // Encoded, because src can come from a visitor and this message goes to the log.
        $image = $this->images[$src] ?? throw new \InvalidArgumentException(
            '<Image> has no ' . json_encode($src, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . ": it takes files that were in public/ at build time; use <img> for others"
        );
        if (!in_array($loading, ['lazy', 'eager'], true)) {
            throw new \InvalidArgumentException('<Image> loading is "lazy" or "eager"');
        }
        $variants = $image['variants'];
        $url = $variants ? end($variants) : Escape::path($src);
        $set = [];
        foreach (count($variants) > 1 ? $variants : [] as $width => $variant) {
            $set[] = "$variant {$width}w";
        }

        return Escape::attr('src', $url)
            . ($set ? Escape::attr('srcset', implode(', ', $set)) . Escape::attr('sizes', $sizes) : '')
            . Escape::attr('width', $image['width'])
            . Escape::attr('height', $image['height'])
            . Escape::attr('alt', $alt)
            . Escape::attr('class', $class)
            . Escape::attr('loading', $loading)
            // The main picture of a page should not wait in the queue.
            . ($loading === 'eager' ? ' fetchpriority="high"' : '')
            . ' decoding="async"';
    }
}
