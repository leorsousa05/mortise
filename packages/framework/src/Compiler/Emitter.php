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
use Mortise\Runtime\Escape;

/**
 * Turns a markup tree into PHP. Template text is only ever emitted inside PHP strings, and
 * statements sit on the same line as their source, so a runtime error points at the .mortise line.
 */
final class Emitter
{
    private const ESCAPE = '\\' . Escape::class;
    private const URL = ['href', 'src', 'action', 'formaction', 'poster', 'cite', 'background', 'xlink:href'];
    /** Attributes whose value is code, markup, CSS or a list of URLs: escaping cannot make them safe. */
    private const NO_EXPRESSION = ['style', 'srcdoc', 'srcset', 'imagesrcset', 'ping'];
    private const NO_EXPRESSION_ON = [
        'script' => ['src', 'href', 'xlink:href'],
        'base' => ['href'],
        'animate' => ['values', 'to', 'from', 'by', 'attributename'],
        'set' => ['to', 'attributename'],
        'animatetransform' => ['values', 'to', 'from', 'by', 'attributename'],
        'animatemotion' => ['values', 'to', 'from', 'by'],
    ];

    private string $code = '<?php ';
    private int $line = 1;

    private function __construct(private readonly string $file) {}

    public static function emit(array $nodes, string $file): string
    {
        $emitter = new self($file);
        $emitter->nodes($nodes);

        return $emitter->code;
    }

    private function nodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            match (true) {
                $node instanceof Text => $this->literal($node->text),
                $node instanceof Expr => $this->output($node),
                $node instanceof Element => $this->element($node),
                $node instanceof IfBlock => $this->ifBlock($node),
                $node instanceof EachBlock => $this->each($node),
            };
        }
    }

    private function output(Expr $expr): void
    {
        $method = $expr->raw ? 'str' : 'text';
        $this->write('echo ' . self::ESCAPE . "::$method(($expr->code));", $expr->line);
    }

    private function element(Element $element): void
    {
        $tag = $element->tag;
        // shortcut: components, slots and templates are compiled once the component runtime exists (task 5).
        if (ctype_upper($tag[0]) || $tag === 'slot' || $tag === 'template') {
            $this->fail(Code::BadMarkup, $element->line, "<$tag> is not supported yet");
        }
        $this->literal("<$tag", $element->line);
        $names = array_map(fn (Attribute $a) => strtolower($a->name), $element->attributes);
        $loads = strtolower($tag) === 'link' && $this->loadsCode($element);
        foreach ($element->attributes as $attribute) {
            $this->attribute(strtolower($tag), $attribute, $names, $loads);
        }
        $this->literal('>');
        $this->nodes($element->children);
        if (!in_array($tag, MarkupParser::VOID, true)) {
            $this->literal("</$tag>");
        }
    }

    /** A <link> whose rel is unknown or pulls in CSS or script, so its href must be fixed. */
    private function loadsCode(Element $link): bool
    {
        foreach ($link->attributes as $attribute) {
            if (strtolower($attribute->name) === 'rel') {
                $value = $attribute->value;
                if ($value instanceof Expr || array_filter($value ?? [], fn ($part) => $part instanceof Expr)) {
                    return true;
                }

                return (bool) preg_match('/stylesheet|preload/i', $this->decode(implode('', $value ?? [])));
            }
        }

        return false;
    }

    /** @param list<string> $names lower-cased names of all attributes on the element */
    private function attribute(string $tag, Attribute $attribute, array $names, bool $loads): void
    {
        [$name, $value, $line] = [$attribute->name, $attribute->value, $attribute->line];
        $lower = strtolower($name);
        if (!preg_match('/^[A-Za-z_:@][\w:.\-]*$/', $name) || count(array_keys($names, $lower, true)) > 1) {
            $this->fail(Code::BadAttribute, $line, "Invalid or repeated attribute '$name'");
        }
        if ($value === null) {
            $this->literal(" $name", $line);

            return;
        }
        $url = in_array($lower, self::URL, true) || ($tag === 'object' && $lower === 'data');
        $parts = $value instanceof Expr ? [$value] : $value;

        if (!array_filter($parts, fn ($part) => $part instanceof Expr)) {
            $text = $this->decode(implode('', $parts));
            if ($url && !Escape::safeUrl($text)) {
                $this->fail(Code::UnsafeUrl, $line, "Unsafe URL in $name");
            }
            $this->literal(Escape::attr($name, $text), $line);

            return;
        }

        if (str_starts_with($lower, 'on')
            || in_array($lower, self::NO_EXPRESSION, true)
            || in_array($lower, self::NO_EXPRESSION_ON[$tag] ?? [], true)
            || ($loads && $lower === 'href')
            || ($tag === 'meta' && in_array('http-equiv', $names, true) && in_array($lower, ['content', 'http-equiv'], true))) {
            $this->fail(Code::ForbiddenExpression, $line, "{} is not allowed in $name on <$tag>");
        }
        $php = $value instanceof Expr
            ? "($value->code)"
            : implode(' . ', array_map(
                fn ($part) => $part instanceof Expr
                    ? self::ESCAPE . "::str(($part->code))"
                    : var_export($this->decode($part), true),
                $parts
            ));
        $method = $url ? 'url' : 'attr';
        $this->write('echo ' . self::ESCAPE . "::$method(" . var_export($name, true) . ", $php);", $line);
    }

    /** Entities are decoded so the value is checked and escaped as the browser will read it. */
    private function decode(string $literal): string
    {
        return html_entity_decode($literal, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function ifBlock(IfBlock $block): void
    {
        foreach ($block->branches as $i => [$condition, $children, $line]) {
            $head = match (true) {
                $i === 0 => "if (($condition)) {",
                $condition === null => '} else {',
                default => "} elseif (($condition)) {",
            };
            $this->write($head, $condition === null ? 0 : $line);
            $this->nodes($children);
        }
        $this->write('}');
    }

    private function each(EachBlock $block): void
    {
        $as = ($block->key ? "$block->key => " : '') . $block->value;
        $this->write("foreach (($block->items) as $as) {", $block->line);
        $this->nodes($block->children);
        $this->write('}');
    }

    private function literal(string $text, int $line = 0): void
    {
        $this->write('echo ' . var_export($text, true) . ';', $line);
    }

    private function write(string $statement, int $line = 0): void
    {
        if ($line > $this->line) {
            $this->code .= str_repeat("\n", $line - $this->line);
            $this->line = $line;
        }
        $this->code .= $statement;
        $this->line += substr_count($statement, "\n");
    }

    private function fail(Code $code, int $line, string $message): never
    {
        throw CompileError::at($code, $this->file, $line, $message);
    }
}
