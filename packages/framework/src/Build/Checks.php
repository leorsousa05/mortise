<?php
namespace Mortise\Build;

use Mortise\Runtime\Head;
use Mortise\Runtime\Schema;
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
     * @param array<string, string> $shared the scripts in client/, by file
     */
    public function __construct(
        private readonly string $root,
        private readonly array $site,
        private readonly array $sources,
        private readonly Router $router,
        private readonly array $known,
        private readonly array $shared = [],
        private readonly bool $static = false,
    ) {}

    /**
     * A path built on __DIR__ that leads out of src/. A page or component runs from its compiled copy,
     * which is never in src/, so there every use is one.
     * @param array<string, string> $app code by file
     * @param array<string, string> $compiled source file by compiled path
     * @return list<Diagnostic>
     */
    public static function ownPaths(array $app, array $compiled): array
    {
        foreach ($compiled as $path => $file) {
            $app[$file] = file_get_contents($path);
        }
        $found = [];
        $code = Code::OutsideSource;
        foreach ($app as $file => $source) {
            foreach (OwnPaths::uses($source, $file) as $use) {
                if ($use['out'] || str_ends_with($file, '.mor')) {
                    $found["$file {$use['line']}"] = new Diagnostic($code->value, $file, $use['line'], 'This path is built on __DIR__ and does not lead to the top of the project', $code->fix());
                }
            }
        }

        return array_values($found);
    }

    /**
     * Names that are not there, also in code that no page ran, such as submit() or an untaken {#if}.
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
            foreach (self::unknownNames($tokens) as [$code_, $line, $message]) {
                $found["$file $line $message"] = new Diagnostic($code_->value, $file, $line, $message, $code_->fix());
            }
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
     * Constants, classes, members and methods that do not exist, read from one compiled file.
     * @param list<\PhpToken> $tokens
     * @return list<array{Code, int, string}>
     */
    private static function unknownNames(array $tokens): array
    {
        $names = [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED];
        $arrows = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        // What the compiled header imports by a short name.
        $imports = ['Head' => \Mortise\Runtime\Head::class, 'Request' => \Mortise\Http\Request::class];
        $full = static fn (string $name) => $imports[$name] ?? ltrim($name, '\\');
        $methods = $properties = $asked = [];
        $body = $class = null;
        foreach ($tokens as $i => $t) {
            $next = $tokens[$i + 1] ?? null;
            // Not the first "{": the imports have one too.
            $class ??= $t->is(T_CLASS) && !$tokens[$i - 1]->is(T_DOUBLE_COLON) ? $i : null;
            $body ??= $class !== null && $t->text === '{' ? $i : null;
            if ($t->is(T_FUNCTION)) {
                $methods[strtolower($next->text === '&' ? $tokens[$i + 2]->text : $next->text)] = true;
            } elseif ($t->is(T_PUBLIC) && !$next->is([T_FUNCTION, T_STATIC, T_CONST])) {
                for ($j = $i + 1; !$tokens[$j]->is(T_VARIABLE); $j++);
                $properties[substr($tokens[$j]->text, 1)] = true;
            } elseif ($t->is([T_STRING]) && in_array($t->text, ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists', 'defined', 'method_exists'], true)) {
                // Code that asks first is left alone.
                $asked[] = trim($tokens[$i + 2]->text ?? '', '\'"\\');
            }
        }

        $found = [];
        $typed = [];
        $quoted = false;
        $depth = $braced = 0;
        // Code that may only run with an extension is not judged by the classes this PHP has.
        $optional = (bool) array_filter($tokens, static fn (\PhpToken $t) => $t->text === 'extension_loaded');
        for ($i = $body ?? 0, $count = count($tokens); $i < $count; $i++) {
            $t = $tokens[$i];
            $next = $tokens[$i + 1] ?? null;
            $previous = $tokens[$i - 1] ?? null;
            // An anonymous class and an attribute have rules of their own: nothing inside is judged.
            if (($t->is(T_CLASS) && $previous->is([T_NEW, T_READONLY])) || $t->is(T_ATTRIBUTE)) {
                [$open, $close] = $t->is(T_ATTRIBUTE) ? ['[', ']'] : ['{', '}'];
                for ($level = $t->is(T_ATTRIBUTE) ? 1 : 0; ++$i < $count;) {
                    $text = $tokens[$i]->text;
                    $level += $text === $open || ($open === '{' && $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]))
                        ? 1 : ($text === $close ? -1 : 0);
                    if ($level === 0 && $text === $close) {
                        break;
                    }
                }
                continue;
            }
            // Inside "..." a bare word is text, as in "$row[name]"; "{$...}" is code again.
            if ($t->text === '"' || $t->is([T_START_HEREDOC, T_END_HEREDOC])) {
                $quoted = $t->text === '"' ? !$quoted : $t->is(T_START_HEREDOC);
            } elseif ($quoted && $t->is(T_CURLY_OPEN)) {
                $braced++;
            } elseif ($quoted && $braced && $t->text === '}') {
                $braced--;
            }
            $depth += $t->text === '{' || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : ($t->text === '}' ? -1 : 0);
            if ($quoted && !$braced && $t->is($names)) {
                continue;
            }
            // A parameter's type holds for its own method, until something else is assigned to it.
            if ($t->is(T_FUNCTION) && $depth === 1) {
                $typed = [];
            } elseif (isset($imports[$t->text]) && $next?->is(T_VARIABLE)) {
                $typed[$next->text] = $imports[$t->text];
            } elseif ($t->is(T_VARIABLE) && $next?->text === '=' && !$previous->is([T_STRING])) {
                unset($typed[$t->text]);
            }
            if ($t->text === '$this' && $next?->is($arrows) && ($member = $tokens[$i + 2])->is(T_STRING) && !str_starts_with($member->text, '__')) {
                $call = $tokens[$i + 3]->text === '(';
                if ($call ? !isset($methods[strtolower($member->text)]) && !isset($properties[$member->text]) : !isset($properties[$member->text])) {
                    $found[] = $call
                        ? [Code::MissingFunction, $member->line, "\$this->{$member->text}() does not exist"]
                        : [Code::UnknownVariable, $member->line, "\$this->{$member->text} is not a prop or state"];
                }
                continue;
            }
            // $request->method() and request()->method().
            $on = $t->is(T_VARIABLE) ? $typed[$t->text] ?? null : null;
            $on ??= $t->text === 'request' && !$previous->is([...$arrows, T_DOUBLE_COLON]) && $next?->text === '(' && ($tokens[$i + 2]->text ?? '') === ')' ? \Mortise\Http\Request::class : null;
            if ($on) {
                $arrow = $i + ($t->is(T_VARIABLE) ? 1 : 3);
                if ($tokens[$arrow]->is($arrows) && ($tokens[$arrow + 2]->text ?? '') === '(' && !method_exists($on, $tokens[$arrow + 1]->text)) {
                    $found[] = [Code::MissingFunction, $tokens[$arrow + 1]->line, "{$tokens[$arrow + 1]->text}() is not a method of " . basename(strtr($on, '\\', '/'))];
                }
                continue;
            }
            if (!$t->is($names) || $previous->is([...$arrows, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_GOTO, T_INSTANCEOF, T_CATCH])) {
                continue;
            }
            $name = $full($t->text);
            if (in_array(strtolower($name), ['self', 'static', 'parent', 'true', 'false', 'null'], true) || in_array($name, $asked, true)) {
                continue;
            }
            if ($previous->is(T_NEW)) {
                if (!$optional && !class_exists($name)) {
                    $found[] = [Code::MissingFunction, $t->line, "Class $name does not exist"];
                }
            } elseif ($next?->is(T_DOUBLE_COLON)) {
                $member = $tokens[$i + 2];
                if (!class_exists($name) && !interface_exists($name) && !trait_exists($name)) {
                    if (!$optional) {
                        $found[] = [Code::MissingFunction, $t->line, "Class $name does not exist"];
                    }
                } elseif ($member->is(T_STRING) && ($tokens[$i + 3]->text ?? '') === '(') {
                    if (!method_exists($name, $member->text) && !method_exists($name, '__callStatic')) {
                        $found[] = [Code::MissingFunction, $member->line, "$name::{$member->text}() does not exist"];
                    }
                } elseif ($member->is(T_STRING) && !defined("$name::{$member->text}")) {
                    $found[] = [Code::UnknownVariable, $member->line, "$name::{$member->text} does not exist"];
                }
            } elseif ($next?->text !== '('
                // A type, a named argument or a label, not a value.
                && !($next?->is([T_VARIABLE, T_ELLIPSIS]) || in_array($next?->text, ['&', '|', ':'], true))
                && !in_array($previous->text, [':', '?', '|'], true)
                && !self::inReturnType($tokens, $i)
                && !defined($name)) {
                $found[] = [Code::UnknownVariable, $t->line, "Unknown name '$name'; a variable is written \$$name"];
            }
        }

        return $found;
    }

    /** Whether a name is part of a return type, such as "): (A&B)|C". */
    private static function inReturnType(array $tokens, int $i): bool
    {
        while (--$i > 0 && ($tokens[$i]->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) || in_array($tokens[$i]->text, ['&', '|', '(', ')', '?'], true))) {
        }

        return $tokens[$i]->text === ':' && $tokens[$i - 1]->text === ')';
    }

    /**
     * What Node says about a script, or null when it is fine or Node is not installed.
     * @return ?array{int, string} line and message
     */
    public static function javascript(string $code): ?array
    {
        static $node;
        $find = PHP_OS_FAMILY === 'Windows' ? 'where $PATH:node 2>NUL' : 'command -v node 2>/dev/null';
        // "where" can name several, one to a line.
        $node ??= function_exists('shell_exec') ? trim(explode("\n", (string) shell_exec($find))[0]) : '';
        if ($node === '') {
            return null;
        }
        $file = tempnam(sys_get_temp_dir(), 'mortise');
        rename($file, $file .= '.mjs');
        file_put_contents($file, $code);
        $process = proc_open([$node, '--check', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $status = proc_close($process);
        unlink($file);
        if ($status === 0) {
            return null;
        }
        preg_match('/\.mjs:(\d+)/', $output, $line);
        preg_match('/^SyntaxError: (.*)$/m', $output, $message);

        return [(int) ($line[1] ?? 1), $message[1] ?? 'This is not valid JavaScript'];
    }

    /**
     * @param list<array{url: string, file: string, html: string}> $pages
     * @return list<Diagnostic>
     */
    public function run(array $pages): array
    {
        $this->keyframes();
        $this->states();
        $this->imports();
        $titles = $descriptions = [];
        $noPicture = false;
        foreach ($pages as $page) {
            $html = self::visible($page['html']);
            $this->head($page['url'], $page['file'], $html);
            $this->tags($page['url'], $page['file'], $html);
            $facts = self::facts($html);
            $this->language($page['url'], $page['file'], $facts['lang']);
            $this->data($page['url'], $page['file'], $page['html'], $html);
            // What follows matters only for pages that are meant to be found.
            if ($page['file'] === 'src/pages/404.mor' || $facts['noindex']) {
                continue;
            }
            // A copy that names another page as the real one may say the same as it.
            if (self::isItsOwn($facts['canonical'], $this->site['url'] . Escape::path($page['url']))) {
                $titles[$facts['titles'][0] ?? ''][] = $page;
                $descriptions[$facts['meta']['description'] ?? ''][] = $page;
            }
            $noPicture = $noPicture || ($facts['meta']['og:image'] ?? '') === '';
        }
        $this->repeated(Code::DuplicateTitle, 'title', $titles);
        $this->repeated(Code::DuplicateDescription, 'description', $descriptions);
        // Without an address the config is broken, and that is already reported.
        if ($this->site['url'] !== '') {
            if ($this->site['name'] === null) {
                $this->report(Code::NoSiteName, 'config/site.php', 1, "The site has no 'name', so llms.txt, the data about the site and localBusiness() are left out");
            }
            if ($noPicture) {
                $this->report(Code::NoSharePicture, 'config/site.php', 1, 'There is no picture for shared links');
            }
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

    /** @return array{titles: list<string>, meta: array<string, string>, lang: string, noindex: bool, canonical: string} decoded text; meta by lower-case name or property */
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

        $canonical = '';
        foreach (self::elements($head, 'link') as [, $found]) {
            if (strcasecmp($found['rel'] ?? '', 'canonical') === 0) {
                $canonical = $found['href'] ?? '';
            }
        }

        return [
            'canonical' => $canonical,
            'titles' => array_map(fn (string $title) => trim(html_entity_decode($title, ENT_QUOTES | ENT_HTML5)), $titles[1]),
            'meta' => $meta,
            'lang' => self::elements($visible, 'html')[0][1]['lang'] ?? '',
            'noindex' => Head::hidden($robots),
        ];
    }

    /** False for a page that names another as the real one. */
    public static function isItsOwn(string $canonical, string $address): bool
    {
        // One may be written with its letters and the other with them encoded.
        return $canonical === '' || rawurldecode($canonical) === rawurldecode($address);
    }

    /** @param array<string, list<array{url: string, file: string}>> $pages by what they say */
    private function repeated(Code $code, string $what, array $pages): void
    {
        // A page without one is reported as such.
        unset($pages['']);
        foreach ($pages as $same) {
            if (count($same) < 2) {
                continue;
            }
            $urls = implode(', ', array_slice(array_column($same, 'url'), 0, 3)) . (count($same) > 3 ? ' and more' : '');
            $this->report($code, $same[1]['file'], 1, "The same $what on $urls");
        }
    }

    private function language(string $url, string $file, string $lang): void
    {
        $want = $this->site['language'] ?? null;
        if ($lang === '') {
            $this->report(Code::PageLanguage, $file, 1, "$url has no <html lang>");
        } elseif ($want !== null && !str_starts_with(strtolower("$lang-"), strtolower("$want-")) && !str_starts_with(strtolower("$want-"), strtolower("$lang-"))) {
            // en and en-GB agree; en and pt do not.
            $this->report(Code::PageLanguage, $file, 1, "$url has lang=\"$lang\" and the site's language is $want");
        }
    }

    /** The structured data of a page: complete, and about what the page shows. */
    private function data(string $url, string $file, string $html, string $visible): void
    {
        // Head prints these, so their form is known and they never hold "<".
        preg_match_all('~<script type="application/ld\+json">([^<]*+)</script>~', $html, $found);
        $text = null;
        foreach ($found[1] as $json) {
            $data = json_decode($json, true);
            if (!is_array($data)) {
                continue;
            }
            foreach (array_is_list($data) && $data ? $data : [$data] as $entry) {
                if (!isset($entry['@context']) || !(isset($entry['@type']) || isset($entry['@graph']))) {
                    $this->report(Code::BadJsonLd, $file, 1, "$url has JSON-LD without @context or @type");
                }
            }
            foreach (Schema::nodes($data) as $node) {
                if (!in_array('FAQPage', (array) ($node['@type'] ?? []), true) || !is_array($node['mainEntity'] ?? null)) {
                    continue;
                }
                $text ??= self::bare(html_entity_decode(strip_tags(preg_replace('~<head\b.*?</head>~si', '', $visible) ?? $visible), ENT_QUOTES | ENT_HTML5));
                $questions = array_is_list($node['mainEntity']) ? $node['mainEntity'] : [$node['mainEntity']];
                foreach ($questions as $question) {
                    $name = $question['name'] ?? null;
                    if (is_string($name) && !str_contains($text, self::bare($name))) {
                        $this->report(Code::HiddenQuestion, $file, 1, "$url does not show the question \"$name\"");
                    }
                }
            }
        }
    }

    /** Text without any space, so that line breaks and markup between words do not count. */
    private static function bare(string $text): string
    {
        // No /u: bytes that are not UTF-8 must not make this fail.
        // Spaces that do not break, and the curly quotes an editor puts in, count as the plain ones.
        $text = strtr($text, ["\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{202F}" => ' ', "\u{00A0}" => ' ']);

        return preg_replace('/\s+/', '', $text);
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

    /** An import of a shared file that is not there fails only in the browser, so it is looked for here. */
    private function imports(): void
    {
        $scripts = [];
        foreach ($this->sources as $file => $source) {
            $blocks = BlockSplitter::split($source, $file);
            if ($blocks->client !== null) {
                $scripts[] = [$file, $blocks->clientLine, $blocks->client];
            }
        }
        foreach ($this->shared as $file => $code) {
            $scripts[] = ["src/$file", 1, $code];
        }
        // Comments and strings are matched and skipped, so that what they quote is not taken for an import.
        $import = '~(?:\bfrom|\bimport\s*\(?)\s*(["\'])((?:(?:src/)?client/|\./)[^"\'\n]*)\1(?!\s*\+)'
            . '|(?://[^\n]*|/\*.*?\*/|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'|`(?:[^`\\\\]|\\\\.)*+`)(*SKIP)(*F)~s';
        foreach ($scripts as [$file, $first, $code]) {
            preg_match_all($import, $code, $found, PREG_OFFSET_CAPTURE);
            foreach ($found[2] as [$name, $at]) {
                if (!isset($this->shared[$name])) {
                    $this->report(Code::MissingModule, $file, $first + substr_count($code, "\n", 0, $at), "There is no file for the import '$name'");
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
        $hidden = $file === 'src/pages/404.mor' || $noindex;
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
        // A static host serves a page from its folder, so relative links start inside it.
        $from = str_starts_with($base, '/') ? $base : ($this->static ? rtrim($url, '/') . '/' : $url);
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
