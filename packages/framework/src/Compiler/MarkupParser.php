<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\Node\Attribute;
use Mortise\Compiler\Node\EachBlock;
use Mortise\Compiler\Node\Element;
use Mortise\Compiler\Node\Expr;
use Mortise\Compiler\Node\IfBlock;
use Mortise\Compiler\Node\Text;

final class MarkupParser
{
    public const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    private int $pos = 0;
    private int $closerLine = 0;

    private function __construct(private readonly string $src, private readonly string $file, private readonly bool $live) {}

    /** In live markup the braces hold the live language, which is kept as written and read later. */
    public static function parse(string $markup, string $file, bool $live = false): array
    {
        $parser = new self($markup, $file, $live);
        [$nodes, $end] = $parser->nodes();
        if ($end !== null) {
            $parser->fail("'$end' closes nothing");
        }

        return $nodes;
    }

    /**
     * Reads siblings until something closes their parent.
     * @return array{list<object>, ?string} nodes, and the closer: "</tag>", "{/if}", "{:else...}" or null at the end
     */
    private function nodes(): array
    {
        $nodes = [];
        while ($this->pos < strlen($this->src)) {
            if ($this->take('<!--')) {
                $this->through('-->');
            } elseif ($m = $this->match('~\G</([A-Za-z][\w.:-]*)\s*>~')) {
                return [$nodes, "</{$m[1]}>"];
            } elseif ($m = $this->match('~\G\{(/(?:if|each)|:else)~')) {
                $start = $this->pos - strlen($m[0]);
                $this->pos = $start + 1;
                $rest = $this->braceContent($start);
                $this->closerLine = $this->line($start);

                return [$nodes, '{' . trim($rest) . '}'];
            } elseif ($m = $this->match('~\G<([A-Za-z][\w.:-]*)~')) {
                $nodes[] = $this->element($m[1]);
            } elseif ($this->peek('<{') || $this->peek('</')) {
                $this->fail('Broken tag');
            } elseif ($this->peek('<!')) {
                $from = $this->pos;
                $this->through('>');
                $nodes[] = new Text($this->literal(substr($this->src, $from, $this->pos - $from)));
            } elseif ($this->peek('{')) {
                $nodes[] = $this->brace();
            } else {
                // Possessive: backtracking over a long run of "<" would exhaust PCRE.
                $m = $this->match('~\G(?:[^<{]++|<(?![A-Za-z/!{]))++~');
                // A "<" left in text must stay text, whatever ends up next to it in the output.
                $nodes[] = new Text(str_replace('<', '&lt;', $this->literal($m[0])));
            }
        }

        return [$nodes, null];
    }

    private function element(string $tag): Element
    {
        $line = $this->line($this->pos);
        $lower = strtolower($tag);
        if ($lower === 'style') {
            $this->fail('<style> belongs at the start of a line, outside the markup');
        }
        if ($lower === 'server' || $lower === 'client') {
            $this->fail('Write <' . ucfirst($lower) . '> at the start of a line, outside the markup', $line);
        }
        $attributes = $this->attributes();
        if ($this->take('/>') || (in_array($lower, self::VOID, true) && $tag === $lower && $this->take('>'))) {
            return new Element($tag, $attributes, [], $line);
        }
        if (!$this->take('>')) {
            $this->fail("Broken <$tag> tag");
        }
        if ($lower === 'script') {
            if (!$this->match('~\G\s*</script\s*>~i')) {
                $this->fail('Inline <script> is not allowed; use <Client> or a file in public/');
            }

            return new Element($tag, $attributes, [], $line);
        }
        [$children, $end] = $this->nodes();
        if ($end !== "</$tag>") {
            $this->fail($end === null ? "<$tag> is never closed" : "Expected </$tag>, found $end", $end === null ? $line : null);
        }

        return new Element($tag, $attributes, $children, $line);
    }

    /** @return list<Attribute> */
    private function attributes(): array
    {
        $attributes = [];
        while (true) {
            $this->match('~\G\s+~');
            if ($this->peek('>') || $this->peek('/>') || $this->pos >= strlen($this->src)) {
                return $attributes;
            }
            $line = $this->line($this->pos);
            $name = $this->match('~\G[^\s=/>"\'{}<]+~') ?? $this->fail('Expected an attribute name');
            $value = null;
            if ($this->match('~\G\s*=\s*~')) {
                $value = match (true) {
                    $this->peek('{') => $this->interpolation(),
                    $this->peek('"'), $this->peek("'") => $this->quoted(),
                    default => $this->fail('Attribute values need quotes or {}'),
                };
            }
            $attributes[] = new Attribute($name[0], $value, $line);
        }
    }

    /** @return list<string|Expr> */
    private function quoted(): array
    {
        $quote = $this->src[$this->pos++];
        $parts = [];
        while (!$this->take($quote)) {
            if ($this->peek('{')) {
                $parts[] = $this->interpolation();
            } else {
                $m = $this->match('~\G[^{' . $quote . ']+~') ?? $this->fail('Unclosed attribute value');
                $parts[] = $this->literal($m[0]);
            }
        }

        return $parts;
    }

    /** `{...}` inside an attribute: values only, no blocks. */
    private function interpolation(): Expr
    {
        if ($this->match('~\G\{[#:/@]~')) {
            $this->fail('Blocks and {@html} are not allowed in attributes');
        }

        return $this->brace();
    }

    private function brace(): Expr|IfBlock|EachBlock
    {
        $start = $this->pos;
        $line = $this->line($start);
        $this->pos++;
        if ($this->match('~\G#if\b~')) {
            $codeLine = $this->codeLine();

            return $this->ifBlock($codeLine, $this->expression($start, $line));
        }
        if ($this->match('~\G#each\b~')) {
            return $this->eachBlock($line, $this->braceContent($start));
        }
        $raw = (bool) $this->match('~\G@html\b~');
        if ($this->peek('#') || $this->peek('@')) {
            $this->fail('Unknown block; there are {#if}, {#each} and {@html}', $line);
        }

        $codeLine = $this->codeLine();

        return new Expr($this->expression($start, $line), $raw, $codeLine);
    }

    /** The line where the code starts, which may be below its "{". */
    private function codeLine(): int
    {
        return $this->line($this->pos + strspn($this->src, " \t\r\n", $this->pos));
    }

    private function braceContent(int $start): string
    {
        $end = ExprScanner::end($this->src, $this->pos)
            ?? throw CompileError::at(Code::BadExpression, $this->file, $this->line($start), 'Unclosed {');
        $content = substr($this->src, $this->pos, $end - $this->pos);
        $this->pos = $end + 1;

        return $content;
    }

    private function expression(int $start, int $line): string
    {
        $code = $this->braceContent($start);

        return $this->live ? trim($code) : ExprScanner::check($code, $this->file, $line);
    }

    private function ifBlock(int $line, string $condition): IfBlock
    {
        $branches = [];
        $branchLine = $line;
        while (true) {
            [$children, $end] = $this->nodes();
            $branches[] = [$condition, $children, $branchLine];
            if ($end === '{/if}') {
                return new IfBlock($branches, $line);
            }
            if ($condition !== null && $end === '{:else}') {
                $condition = null;
            } elseif ($condition !== null && preg_match('~^(\{:else\s+if\b)(.*)\}$~s', (string) $end, $m)) {
                $branchLine = $this->closerLine + substr_count($m[1], "\n");
                $condition = $this->live ? trim($m[2]) : ExprScanner::check($m[2], $this->file, $branchLine);
            } else {
                $this->fail($end === null ? '{#if} is never closed' : "Expected {/if}, found $end", $end === null ? $line : null);
            }
        }
    }

    private function eachBlock(int $line, string $content): EachBlock
    {
        if ($this->live) {
            if (!preg_match('~^(.+?)\sas\s+([A-Za-z_]\w*)\s*\((.+)\)\s*$~s', $content, $m)) {
                $this->fail('Write {#each items as item (item.id)}, with what tells the rows apart in the brackets', $line);
            }

            return $this->rows(trim($m[1]), trim($m[3]), $m[2], $line);
        }
        if (!preg_match('~^(.+)\sas\s+(?:(\$[A-Za-z_]\w*)\s*=>\s*)?(\$[A-Za-z_]\w*)\s*$~s', $content, $m)) {
            $this->fail('Write {#each $items as $item}', $line);
        }
        $items = ExprScanner::check($m[1], $this->file, $line);
        foreach ([$m[2], $m[3]] as $variable) {
            if ($variable === '$this' || in_array($variable, Php::SUPERGLOBALS, true)) {
                $this->fail("$variable cannot be a loop variable", $line);
            }
        }

        return $this->rows($items, $m[2] ?: null, $m[3], $line);
    }

    private function rows(string $items, ?string $key, string $value, int $line): EachBlock
    {
        [$children, $end] = $this->nodes();
        if ($end !== '{/each}') {
            $this->fail($end === null ? '{#each} is never closed' : "Expected {/each}, found $end", $end === null ? $line : null);
        }

        return new EachBlock($items, $key, $value, $children, $line);
    }

    /** Template text must never be able to open a PHP tag in the compiled file. */
    private function literal(string $text): string
    {
        if (str_contains($text, '<?')) {
            $this->fail('PHP tags are not allowed in markup');
        }

        return $text;
    }

    private function peek(string $text): bool
    {
        return substr_compare($this->src, $text, $this->pos, strlen($text)) === 0;
    }

    private function take(string $text): bool
    {
        if ($this->pos >= strlen($this->src) || !$this->peek($text)) {
            return false;
        }
        $this->pos += strlen($text);

        return true;
    }

    /** @return ?array<string> match at the current position, which then moves past it */
    private function match(string $pattern): ?array
    {
        if (!preg_match($pattern, $this->src, $m, 0, $this->pos)) {
            return null;
        }
        $this->pos += strlen($m[0]);

        return $m;
    }

    private function through(string $end): void
    {
        $at = strpos($this->src, $end, $this->pos);
        if ($at === false) {
            $this->fail("Missing $end");
        }
        $this->pos = $at + strlen($end);
    }

    private function line(int $pos): int
    {
        return substr_count($this->src, "\n", 0, $pos) + 1;
    }

    private function fail(string $message, ?int $line = null): never
    {
        throw CompileError::at(Code::BadMarkup, $this->file, $line ?? $this->line(min($this->pos, strlen($this->src))), $message);
    }
}
