<?php
namespace Mortise\Build;

use Mortise\Runtime\Head;
use Mortise\Runtime\Escape;
use Mortise\Code;
use Mortise\Compiler\BlockSplitter;
use Mortise\Compiler\ServerBlock;
use Mortise\Diagnostic;
use Mortise\Http\Router;

/** What "check" looks for beyond a clean compile and render: in the sources, then in the HTML. */
final class Checks
{
    /** @var array<string, Diagnostic> once each, however many pages show it */
    private array $found = [];

    /**
     * @param array<string, string> $sources by file
     * @param array<class-string, list<string>> $known URLs of static pages with a [parameter]
     */
    public function __construct(
        private readonly string $root,
        private readonly array $site,
        private readonly array $sources,
        private readonly Router $router,
        private readonly array $known,
    ) {}

    /**
     * Calls to functions that are not there, also in code that no page ran, such as submit().
     * Compiled files keep the line numbers of their sources.
     * @param array<string, string> $compiled source file by compiled path
     * @return list<Diagnostic>
     */
    public static function missingFunctions(array $compiled): array
    {
        $found = [];
        foreach ($compiled as $path => $file) {
            $code = file_get_contents($path);
            $tokens = array_values(array_filter(\PhpToken::tokenize($code), fn (\PhpToken $t) => !$t->isIgnorable()));
            foreach ($tokens as $i => $token) {
                if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) || ($tokens[$i + 1]->text ?? '') !== '('
                    || $tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_ATTRIBUTE])
                    // "function &name(" declares one too.
                    || ($tokens[$i - 1]->text === '&' && $tokens[$i - 2]->is(T_FUNCTION))) {
                    continue;
                }
                $name = ltrim($token->text, '\\');
                // The second is what every compiled file imports: request(), redirect() and so on.
                // Code that asks first is left alone.
                $guarded = '/\b(?:function_exists|is_callable)\(\s*[\'"]\\\\*' . preg_quote($name, '/') . '[\'"]/';
                if (function_exists($name) || function_exists("Mortise\\Runtime\\$name") || preg_match($guarded, $code)) {
                    continue;
                }
                $missing = Code::MissingFunction;
                $found["$file {$token->line} $name"] = new Diagnostic($missing->value, $file, $token->line, "$name() does not exist in this PHP", $missing->fix());
            }
        }

        return array_values($found);
    }

    /**
     * @param list<array{url: string, file: string, html: string}> $pages
     * @return list<Diagnostic>
     */
    public function run(array $pages): array
    {
        $this->keyframes();
        $this->states();
        foreach ($pages as $page) {
            $html = self::visible($page['html']);
            $this->head($page['url'], $page['file'], $html);
            $this->tags($page['url'], $page['file'], $html);
        }

        return array_values($this->found);
    }

    /** What is not part of the page is left out: comments, code and templates. */
    public static function visible(string $html): string
    {
        // Possessive, so a long block does not run PCRE out of backtracking.
        return preg_replace(
            '~<!--(?:[^-]++|-(?!->))*+-->|<(script|style|template)\b[^>]*+>(?:[^<]++|<(?!/\1\b))*+</\1\s*>~i',
            '',
            $html
            // Null when PCRE gives up on a huge page: then the whole page is looked at.
        ) ?? $html;
    }

    /** @return array{titles: list<string>, meta: array<string, string>, lang: string, noindex: bool} decoded text; meta by lower-case name or property */
    public static function facts(string $visible): array
    {
        $head = preg_match('~<head\b[^>]*>(.*?)</head>~si', $visible, $m) ? $m[1] : '';
        preg_match_all('~<title\b[^>]*>(.*?)</title>~si', $head, $titles);
        $meta = [];
        foreach (self::elements($head, 'meta') as [, $found]) {
            // "property" is for Open Graph names, which have a colon.
            $property = $found['property'] ?? '';
            $meta[strtolower($found['name'] ?? (str_contains($property, ':') ? $property : ''))] = trim($found['content'] ?? '');
        }
        // Every robots tag counts, also one outside <head>: the strictest one wins.
        $robots = '';
        foreach (self::elements($visible, 'meta') as [, $found]) {
            if (strcasecmp($found['name'] ?? '', 'robots') === 0) {
                $robots .= ($found['content'] ?? '') . ',';
            }
        }

        return [
            'titles' => array_map(fn (string $title) => trim(html_entity_decode($title, ENT_QUOTES | ENT_HTML5)), $titles[1]),
            'meta' => $meta,
            'lang' => self::elements($visible, 'html')[0][1]['lang'] ?? '',
            'noindex' => Head::hidden($robots),
        ];
    }

    private function keyframes(): void
    {
        $first = [];
        foreach ($this->sources as $file => $source) {
            $blocks = BlockSplitter::split($source, $file);
            $css = preg_replace_callback('~/\*.*?\*/~s', fn (array $m) => preg_replace('/[^\n]/', ' ', $m[0]), $blocks->style ?? '');
            preg_match_all('/@(?:-\w+-)?keyframes\s+([^\s{]+)/i', $css, $names, PREG_OFFSET_CAPTURE);
            foreach ($names[1] as [$name, $at]) {
                $first[$name] ??= $file;
                if ($first[$name] !== $file) {
                    $line = $blocks->styleLine + substr_count($css, "\n", 0, $at);
                    $this->report(Code::DuplicateKeyframes, $file, $line, "@keyframes $name is also in {$first[$name]}");
                }
            }
        }
    }

    private function states(): void
    {
        foreach ($this->sources as $file => $source) {
            $blocks = BlockSplitter::split($source, $file);
            $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
            $code = implode("\n", array_column($server->methods, 'code'));
            foreach ($server->state as $state) {
                $variable = '\$this->' . $state->name . '\b';
                // "= value", "??= value", "[] = value", or a place in "[$a, $this->x] = ...".
                // ...also as the target of "[...] =" or of foreach.
                $set = "/$variable(?:\\[[^\\]]*\\])*\\s*(?:\\?\\?)?=(?![=>])|\\[[^\\]]*{$variable}[^\\]]*\\]\\s*=(?![=>])"
                    . "|\\bas\\s+(?:\\$\\w+\\s*=>\\s*)?&?$variable/";
                if ($state->default === null && !preg_match($set, $code)) {
                    $this->report(Code::UnsetState, $file, $state->line, "state \${$state->name} has no default and nothing sets it");
                }
            }
        }
    }

    private function head(string $url, string $file, string $html): void
    {
        ['titles' => $titles, 'meta' => $meta, 'noindex' => $noindex] = self::facts($html);
        if (count($titles) > 1) {
            $this->report(Code::PageHead, $file, 1, "$url has two <title> elements");
        } elseif (($titles[0] ?? '') === '') {
            $this->report(Code::PageHead, $file, 1, "$url has no title");
        }
        // Nobody sees the description of a page that search engines are told to skip.
        $hidden = $file === 'pages/404.mor' || $noindex;
        if (!$hidden && ($meta['description'] ?? '') === '') {
            $this->report(Code::PageHead, $file, 1, "$url has no description");
        }
    }

    /** @return list<array{string, array<string, string>}> tag name and attributes, lower-cased */
    private static function elements(string $html, string $names): array
    {
        $value = '(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)';
        preg_match_all("~<($names)\\b((?:[\\s/]+[^\\s\"'>/=]+(?:\\s*=\\s*$value)?)*+)[\\s/]*>~i", $html, $tags, PREG_SET_ORDER);
        $elements = [];
        foreach ($tags as [, $tag, $attributes]) {
            preg_match_all("~([^\\s\"'>/=]+)(?:\\s*=\\s*($value))?~", $attributes, $pairs, PREG_SET_ORDER);
            $found = [];
            foreach ($pairs as $pair) {
                $found[strtolower($pair[1])] ??= html_entity_decode(trim($pair[2] ?? '', '"\''), ENT_QUOTES | ENT_HTML5);
            }
            $elements[] = [strtolower($tag), $found];
        }

        return $elements;
    }

    private function tags(string $url, string $file, string $html): void
    {
        // <base href> moves where relative links start.
        $base = self::elements($html, 'base')[0][1]['href'] ?? '';
        $from = str_starts_with($base, '/') ? $base : $url;
        $links = ['a' => ['href'], 'link' => ['href'], 'img' => ['src'], 'video' => ['src', 'poster'], 'audio' => ['src'], 'source' => ['src'], 'form' => ['action']];
        foreach (self::elements($html, implode('|', array_keys($links))) as [$tag, $found]) {
            if ($tag === 'img' && !isset($found['alt'])) {
                [$at, $line] = $this->imageWithoutAlt($found['src'] ?? '', $file);
                $this->report(Code::MissingAlt, $at, $line, 'An <img> has no alt: ' . ($found['src'] ?? ''));
            }
            $posts = $tag === 'form' && strcasecmp($found['method'] ?? '', 'post') === 0;
            // Without an action, a form posts to the page it is on.
            $implied = $posts && trim($found['action'] ?? '') === '';
            if ($implied) {
                $found['action'] = $url;
            }
            foreach ($links[$tag] as $attribute) {
                $link = trim($found[$attribute] ?? '');
                if ($link === '') {
                    continue;
                }
                $why = $this->problemWith($link, $from, $posts);
                if ($why !== null) {
                    // An implied action is written nowhere.
                    [$at, $line] = $implied ? [$file, 1] : $this->source($link, $file);
                    $this->report(Code::BrokenLink, $at, $line, "'$link' $why");
                }
            }
        }
    }

    /** Null when the link is fine, or leads to another site: only our own addresses are checked. */
    private function problemWith(string $link, string $from, bool $posts): ?string
    {
        $site = $this->site['url'];
        if ($site !== '' && ($link === $site || str_starts_with($link, "$site/"))) {
            $link = substr($link, strlen($site)) ?: '/';
        }
        if (preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $link)) {
            return null;
        }
        $path = preg_split('/[?#]/', $link)[0];
        if ($path === '') {
            if (!$posts) {
                return null;
            }
            $path = $from;
        }
        if ($path[0] !== '/') {
            $path = substr($from, 0, strrpos($from, '/') + 1) . $path;
        }
        $segments = [];
        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);
        $file = "{$this->root}/public$path";
        // The build writes some of these; hidden files are never published.
        $published = !preg_match('~(^|/)\.(?!well-known/)~', $path) && (is_file($file) || is_file("$file/index.html"));
        $written = in_array($path, ['/sitemap.xml', '/robots.txt'], true) || ($path === '/llms.txt' && $this->site['name'] !== null);
        if (!$posts && ($published || $written || str_starts_with($path, '/_mortise/'))) {
            return null;
        }

        $match = $this->router->match(Escape::path($path));
        $page = $match?->value;
        if ($page === null || (isset($this->known[$page]) && !in_array($path, $this->known[$page], true))) {
            return 'is neither a page nor a file in public/';
        }
        foreach ($match->params as $name => $value) {
            if (in_array($page::PROPS[$name] ?? null, ['int', '?int'], true) && (string) (int) $value !== $value) {
                return "needs a number for [$name]";
            }
        }

        return $posts && !method_exists($page, 'submit') ? 'is posted to, and that page has no submit()' : null;
    }

    /**
     * The .mor line that wrote an attribute value out, if one did.
     * @return array{string, int} the page's first line when it was made while rendering
     */
    private function source(string $value, string $otherwise): array
    {
        foreach ($value === '' ? [] : $this->sources as $file => $source) {
            foreach (["\"$value\"", "'$value'"] as $quoted) {
                $at = strpos($source, $quoted);
                if ($at !== false) {
                    return [$file, 1 + substr_count($source, "\n", 0, $at)];
                }
            }
        }

        return [$otherwise, 1];
    }

    /** @return array{string, int} of the first <img> in the sources that shows $src and has no alt */
    private function imageWithoutAlt(string $src, string $otherwise): array
    {
        foreach ($this->sources as $file => $source) {
            preg_match_all('~<img\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>~i', $source, $images, PREG_OFFSET_CAPTURE);
            foreach ($images[0] as [$image, $at]) {
                if (str_contains($image, "\"$src\"") && !preg_match('/\salt\b/i', $image)) {
                    return [$file, 1 + substr_count($source, "\n", 0, $at)];
                }
            }
        }

        return [$otherwise, 1];
    }

    private function report(Code $code, string $file, int $line, string $message): void
    {
        $this->found["{$code->value} $file $line $message"] ??= new Diagnostic($code->value, $file, $line, $message, $code->fix());
    }
}
