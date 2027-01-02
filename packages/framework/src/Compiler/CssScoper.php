<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

/**
 * Keeps a component's CSS to its own elements: each selector gets the component's attribute
 * on its last part, so child components and HTML from elsewhere do not match.
 */
final class CssScoper
{
    /** At-rules whose block is not a list of selectors. */
    private const OPAQUE = '/^@(-\w+-)?(keyframes|font-face|font-feature-values|page|property|counter-style)\b/i';

    private const MAX_NESTING = 16;

    private int $nesting = 0;

    private function __construct(private readonly string $attribute, private readonly string $file, private readonly int $line) {}

    public static function scope(string $css, string $attribute, string $file, int $line): string
    {
        $scoper = new self("[$attribute]", $file, $line);
        // The CSS is inlined, where "</style" would end it, even inside a string or comment.
        if (stripos($css, '</style') !== false) {
            $scoper->fail('</style is not allowed');
        }

        // A browser silently drops the rule that follows one.
        // Comments, strings and url() may hold "//": only their lines are kept.
        $code = preg_replace_callback('~/\*.*?\*/|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'|url\([^)]*+\)~si',
            static fn (array $m) => str_repeat("\n", substr_count($m[0], "\n")), $css) ?? '';
        if (preg_match('~(?:^|[;{}\n])[ \t]*\K//~', $code, $m, PREG_OFFSET_CAPTURE)) {
            throw CompileError::at(Code::BadStyle, $file, $line + substr_count($code, "\n", 0, $m[0][1]), 'CSS has no // comments; write /* */');
        }

        $scoped = $scoper->rules($scoper->withoutComments($css), false);
        // Again: taking a comment out can put the two halves together.
        if (stripos($scoped, '</style') !== false) {
            $scoper->fail('</style is not allowed');
        }

        return $scoped;
    }

    /** @param bool $declarations whether this block belongs to a style rule, so may hold "name: value" */
    private function rules(string $css, bool $declarations): string
    {
        $out = '';
        $start = $depth = 0;
        for ($i = 0; $i < strlen($css); $i = $this->after($css, $i)) {
            $char = $css[$i];
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                if (--$depth < 0) {
                    $this->fail('Unbalanced brackets');
                }
            } elseif ($depth === 0 && $char === ';') {
                $out .= $this->statement(substr($css, $start, $i - $start), $declarations) . ';';
                $start = $i + 1;
            } elseif ($depth === 0 && $char === '}') {
                $this->fail('"}" closes nothing');
            } elseif ($depth === 0 && $char === '{') {
                $close = $this->closingBrace($css, $i);
                $out .= $this->block(substr($css, $start, $i - $start), substr($css, $i + 1, $close - $i - 1), $declarations);
                $start = $close + 1;
                $i = $close;
            }
        }
        if ($depth !== 0) {
            $this->fail('Unbalanced brackets');
        }

        $last = $this->statement(substr($css, $start), $declarations);

        // Stylesheets are joined: anything left open here would run into the next component's.
        return $out . $last . ($last !== '' && !$declarations ? ';' : '');
    }

    /** A declaration, or an at-rule without a block. */
    private function statement(string $text, bool $declarations): string
    {
        $text = trim($text);
        if (!$declarations && $text !== '' && $text[0] !== '@') {
            $this->fail("'$text' is not a rule");
        }
        // They only work at the very top of a stylesheet, which joined component CSS does not have.
        if (preg_match('/^@(import|charset|namespace)\b/i', $text)) {
            $this->fail("$text is not allowed; link a file from public/ in the layout");
        }

        return $text;
    }

    private function block(string $prelude, string $body, bool $declarations): string
    {
        $prelude = $this->trimSelector($prelude);
        // Each level is read again by the one above it.
        if (++$this->nesting > self::MAX_NESTING) {
            $this->fail('CSS is nested too deeply');
        }
        $block = $this->rewrite($prelude, $body, $declarations);
        $this->nesting--;

        return $block;
    }

    private function rewrite(string $prelude, string $body, bool $declarations): string
    {
        if (str_starts_with($prelude, '--')) {
            return preg_replace('/:\s+$/', ':', "$prelude{{$body}}");
        }
        if (preg_match(self::OPAQUE, $prelude)) {
            return $prelude . '{' . trim($body) . '}';
        }
        if (!str_starts_with($prelude, '@')) {
            $prelude = implode(',', array_map($this->selector(...), $this->commaSplit($prelude)));
            $declarations = true;
        }

        return $prelude . '{' . $this->rules($body, $declarations) . '}';
    }

    /** Adds the attribute before the first pseudo-element, or at the end. */
    private function selector(string $selector): string
    {
        $selector = $this->trimSelector($selector);
        // "a,{}" is dropped by the browser; with the attribute added it would match everything.
        if ($selector === '') {
            $this->fail('Empty selector');
        }
        // From Vue and Svelte. A browser would drop the whole rule.
        // Escapes and strings go first: ".md\:deep" and [href$=":global"] are ordinary CSS.
        if (preg_match('/:(global|deep)\b/i', preg_replace('/\\\\.|"[^"]*"|\'[^\']*\'/s', '', $selector))) {
            $this->fail(':global and :deep do not exist; put site-wide CSS in a file in public/');
        }
        // The page's own <html> and <body> are in the layout, so from any other file these never match.
        $last = preg_split('/[\s>+\~]+/', preg_replace('/\\\\.|\([^()]*\)|\[[^]]*\]/s', '', $selector));
        if (preg_match('~^src/(pages|components)/~', $this->file) && preg_match('/^(html|body|:root)(?![\w-])/i', end($last), $m)) {
            $this->fail("'$selector' styles nothing here: {$m[1]} is in the layout; put the rule in the layout's <style> or in a file in public/");
        }
        $depth = 0;
        $at = strlen($selector);
        for ($i = 0; $i < strlen($selector); $i = $this->after($selector, $i)) {
            $char = $selector[$i];
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($depth === 0 && $char === ':'
                && preg_match('/\G(::|:(before|after|first-line|first-letter)(?![\w-]))/i', $selector, $m, 0, $i)) {
                $at = $i;
                break;
            }
        }

        return substr_replace($selector, $this->attribute, $at, 0);
    }

    /** trim(), keeping an escaped space at the end. */
    private function trimSelector(string $selector): string
    {
        $trimmed = trim($selector);
        $backslashes = strlen($trimmed) - strlen(rtrim($trimmed, '\\'));

        return $backslashes % 2 ? "$trimmed " : $trimmed;
    }

    /** @return list<string> */
    private function commaSplit(string $selectors): array
    {
        $parts = [];
        $start = $depth = 0;
        for ($i = 0; $i < strlen($selectors); $i = $this->after($selectors, $i)) {
            $char = $selectors[$i];
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth--;
            } elseif ($depth === 0 && $char === ',') {
                $parts[] = substr($selectors, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($selectors, $start);

        return $parts;
    }

    private function closingBrace(string $css, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < strlen($css); $i = $this->after($css, $i)) {
            $depth += ['{' => 1, '}' => -1][$css[$i]] ?? 0;
            if ($depth === 0) {
                return $i;
            }
        }
        $this->fail('Unclosed {');
    }

    /** The position after the character at $i; a string or an escape counts as one. */
    private function after(string $css, int $i): int
    {
        if ($css[$i] === '\\') {
            return $i + 2;
        }
        if ($css[$i] !== '"' && $css[$i] !== "'") {
            return $i + 1;
        }
        for ($end = $i + 1; $end < strlen($css); $end++) {
            if ($css[$end] === '\\') {
                $end++;
            } elseif ($css[$end] === $css[$i]) {
                return $end + 1;
            }
        }
        $this->fail('Unclosed string');
    }

    private function withoutComments(string $css): string
    {
        // A backslash before a newline joins the two lines; newlines are replaced later.
        $css = str_replace("\0", '', preg_replace('~(?<!\\\\)((?:\\\\\\\\)*+)\\\\\r?\n~', '$1', $css));
        // Escapes, strings and unquoted url() are matched first, so "/*" or a quote inside them stays.
        $pattern = '~(\\\\.|"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'|url\(\s*+(?!["\'])[^)]*+\))|/\*.*?(?:\*/|$)~si';
        $css = preg_replace_callback($pattern, fn (array $m) => ($m[1] ?? '') === '' ? "\0" : $m[1], $css)
            ?? $this->fail('CSS is too complex to read');

        // A comment vanishes, unless that would glue two names into one.
        return str_replace("\0", '', preg_replace('/(?<=[\w-])\0++(?=[\w-])/', ' ', $css));
    }

    private function fail(string $message): never
    {
        throw CompileError::at(Code::BadStyle, $this->file, $this->line, $message);
    }
}
