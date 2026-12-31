<?php
namespace Mortise\Build;

/**
 * For a static site served from a folder, such as name.github.io/project: puts that folder in front
 * of every root address in the finished HTML. Only attributes of real tags and CSS url() change;
 * text, comments and the body of scripts stay as written.
 */
final class BasePath
{
    public static function add(string $html, string $base): string
    {
        if ($base === '') {
            return $html;
        }
        $attributes = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';
        // A comment, an element whose content is not markup, or any other opening tag.
        // Possessive runs: a lazy ".*?" makes PCRE give up on a large script or style.
        $pattern = '~<!--(?:[^-]++|-(?!->))*+-->|(<(script|style|textarea|title)\b' . $attributes . '>)((?:[^<]++|<(?!/\2\b))*+)(</\2\s*>)|<[a-z]' . $attributes . '>~i';

        // The default limit is about a megabyte of one script or style; this grows with the page.
        $limit = ini_set('pcre.backtrack_limit', (string) max(1_000_000, 2 * strlen($html)));
        try {
            return self::rewrite($pattern, $html, $base);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    private static function rewrite(string $pattern, string $html, string $base): string
    {
        return self::checked(preg_replace_callback($pattern, static function (array $m) use ($base): string {
            if (str_starts_with($m[0], '<!--')) {
                return $m[0];
            }
            if (!isset($m[2])) {
                return self::tag($m[0], $base);
            }

            return self::tag($m[1], $base) . (strtolower($m[2]) === 'style' ? self::css($m[3], $base) : $m[3]) . $m[4];
        }, $html));
    }

    private static function tag(string $tag, string $base): string
    {
        // Name by name, so that "href=" inside another value is never taken for an attribute.
        return self::checked(preg_replace_callback('~((?<=[\s"\'/]))([^\s"\'>/=]+)(\s*=\s*)("[^"]*+"|\'[^\']*+\'|[^\s"\'>]++)~', static function (array $m) use ($base): string {
            $name = strtolower($m[2]);
            $value = match (true) {
                in_array($name, ['href', 'src', 'action', 'formaction', 'poster', 'cite', 'background', 'xlink:href', 'data', 'data-island'], true)
                    => preg_replace('~^["\']?\s*\K/(?![/\\\\])~', "$base/", $m[4]),
                in_array($name, ['srcset', 'imagesrcset'], true)
                    => preg_replace('~(?:^["\']?|\s,\s*|,\s+|\s[^\s,]+,)\s*\K/(?![/\\\\])~', "$base/", $m[4]),
                $name === 'style' => self::css($m[4], $base),
                default => $m[4],
            };

            return $m[1] . $m[2] . $m[3] . self::checked($value);
        }, $tag));
    }

    private static function css(string $css, string $base): string
    {
        // Strings and comments are skipped. A url() is matched whole, so its closing quote opens nothing.
        $pattern = '~(\burl\(\s*(?:["\']|&quot;|&apos;)?)(/(?![/\\\\])[^"\')]*+["\']?)'
            . '|(?:/\*(?:[^*]++|\*(?!/))*+\*/|"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\')(*SKIP)(*F)~s';
        // In an attribute the quotes around the whole value are not a CSS string.
        $quote = $css !== '' && ($css[0] === '"' || $css[0] === "'") && str_ends_with($css, $css[0]) ? $css[0] : '';
        $inner = $quote === '' ? $css : substr($css, 1, -1);

        return $quote . self::checked(preg_replace_callback($pattern, static fn (array $m) => $m[1] . $base . $m[2], $inner)) . $quote;
    }

    /** PCRE gives up on some input; a page is never published with its addresses half done. */
    private static function checked(?string $result): string
    {
        return $result ?? throw new \RuntimeException('A page is too large to add the base path to: ' . preg_last_error_msg());
    }
}
