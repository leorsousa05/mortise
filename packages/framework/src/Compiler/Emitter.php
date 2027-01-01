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
 * statements sit on the same line as their source, so a runtime error points at the .mor line.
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

    public const UNSTYLED = ['head', 'meta', 'title', 'link', 'script', 'base'];

    private string $code = '<?php ';
    private int $line = 1;

    /** @var array<string, \Mortise\Diagnostic> mistakes found so far, so that all are said at once */
    private array $errors = [];

    /** @param ?array<string, true> $scope variables the markup may read; null skips the check */
    private function __construct(
        private readonly string $file,
        private readonly ?ComponentMap $map = null,
        private ?array $scope = null,
        private readonly ?string $mark = null,
        private readonly ?Element $root = null,
    ) {}

    /** A whole PHP file for a fragment with no component around it. */
    public static function emit(array $nodes, string $file): string
    {
        $emitter = new self($file);
        $emitter->nodes($nodes);

        return $emitter->finished();
    }

    /** Statements to place inside a method that begins on line $line. */
    public static function body(array $nodes, string $file, ComponentMap $map, ?array $scope, int $line, ?string $mark = null, ?Element $root = null): string
    {
        $emitter = new self($file, $map, $scope, $mark, $root);
        $emitter->code = '';
        $emitter->line = $line;
        $emitter->nodes($nodes);

        return $emitter->finished();
    }

    private function finished(): string
    {
        return $this->errors ? throw CompileError::all(array_values($this->errors)) : $this->code;
    }

    private function collect(CompileError $e): void
    {
        foreach ($e->diagnostics as $d) {
            $this->errors["$d->line $d->message"] = $d;
        }
    }

    private function nodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            try {
                match (true) {
                    $node instanceof Text => $this->literal($node->text),
                    $node instanceof Expr => $this->output($node),
                    $node instanceof Element => $this->element($node),
                    $node instanceof IfBlock => $this->ifBlock($node),
                    $node instanceof EachBlock => $this->each($node),
                };
            } catch (CompileError $e) {
                // On to the next one: the code written so far is thrown away with the errors.
                $this->collect($e);
            }
        }
    }

    private function output(Expr $expr): void
    {
        $method = $expr->raw ? 'str' : 'text';
        $php = $this->expr($expr->code, $expr->line);
        $this->write('echo ' . self::ESCAPE . "::$method($php);", $expr->line);
    }

    private function element(Element $element): void
    {
        $tag = $element->tag;
        if ($tag === 'Image') {
            $this->image($element);

            return;
        }
        if (ctype_upper($tag[0])) {
            $this->component($element);

            return;
        }
        if ($tag === 'slot') {
            $this->slot($element);

            return;
        }
        $this->literal("<$tag", $element->line);
        // The attribute that this component's CSS selects on.
        if ($this->mark !== null && !in_array(strtolower($tag), self::UNSTYLED, true)) {
            $this->literal(" $this->mark");
        }
        if ($element === $this->root) {
            foreach ($element->attributes as $attribute) {
                if (preg_match('/^data-(island|when|props)$/i', $attribute->name)) {
                    $this->fail(Code::BadAttribute, $attribute->line, "{$attribute->name} is set by the island itself");
                }
            }
            $this->write('echo $this->__island();');
        }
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
        $url = self::isUrl($tag, $lower);
        $parts = $value instanceof Expr ? [$value] : $value;

        if (!array_filter($parts, fn ($part) => $part instanceof Expr)) {
            $text = $this->decode(implode('', $parts));
            if ($url && !Escape::safeUrl($text)) {
                $this->fail(Code::UnsafeUrl, $line, "Unsafe URL in $name");
            }
            $this->literal(Escape::attr($name, $text), $line);

            return;
        }

        if (str_starts_with($lower, 'on') || self::forbidden($tag, $lower, $names, $loads)) {
            $this->fail(Code::ForbiddenExpression, $line, "{} is not allowed in $name on <$tag>");
        }
        $php = $this->value($value);
        $method = $url ? 'url' : 'attr';
        $this->write('echo ' . self::ESCAPE . "::$method(" . var_export($name, true) . ", $php);", $line);
    }

    public static function isUrl(string $tag, string $attribute): bool
    {
        return in_array($attribute, self::URL, true) || ($tag === 'object' && $attribute === 'data');
    }

    /**
     * Whether escaping cannot make a computed value of this attribute safe.
     * @param list<string> $names lower-cased names of all attributes on the element
     */
    public static function forbidden(string $tag, string $attribute, array $names, bool $loads): bool
    {
        return in_array($attribute, self::NO_EXPRESSION, true)
            || in_array($attribute, self::NO_EXPRESSION_ON[$tag] ?? [], true)
            || ($loads && $attribute === 'href')
            || ($tag === 'meta' && in_array('http-equiv', $names, true) && in_array($attribute, ['content', 'http-equiv'], true));
    }

    /** <Image> is built in: its size and copies are known from the build. */
    private function image(Element $element): void
    {
        if (array_filter($element->children, fn ($node) => !$node instanceof Text || trim($node->text) !== '')) {
            $this->fail(Code::BadProp, $element->line, '<Image> takes no content');
        }
        $passed = [];
        foreach ($element->attributes as $attribute) {
            [$name, $value] = [$attribute->name, $attribute->value];
            if (!in_array($name, ['src', 'alt', 'sizes', 'class', 'loading'], true) || isset($passed[$name]) || $value === null) {
                $this->fail(Code::BadProp, $attribute->line, "<Image> takes src, alt, sizes, class and loading, each once with a value");
            }
            // Quoted, it must be one of the two words; with {} it is checked when the page renders.
            if ($name === 'loading' && is_array($value) && !in_array($value, [['lazy'], ['eager']], true)) {
                $this->fail(Code::BadProp, $attribute->line, '<Image> loading is "lazy" or "eager"');
            }
            $passed[$name] = $this->value($value);
        }
        if (!isset($passed['src'], $passed['alt'])) {
            $this->fail(Code::BadProp, $element->line, '<Image> requires src and alt (alt="" for decoration)');
        }

        $mark = $this->mark === null ? '' : " $this->mark";
        $this->write('echo \'<img' . $mark . '\', $this->__image(', $element->line);
        foreach ($passed as $name => $php) {
            $this->write("$name: $php, ");
        }
        $this->write("), '>';");
    }

    private function component(Element $element): void
    {
        $tag = $element->tag;
        $component = $this->map?->get($tag)
            ?? $this->fail(Code::UnknownComponent, $element->line, "Unknown component <$tag>");

        $this->write('echo $this->__child(' . var_export($component['class'], true) . ', [', $element->line);
        $passed = [];
        $when = 'visible';
        foreach ($element->attributes as $attribute) {
            $name = $attribute->name;
            if ($name === 'client') {
                $when = $this->staticAttribute($element, 'client');
                if (!$component['island'] || !in_array($when, ['load', 'idle', 'visible'], true)) {
                    $this->fail(Code::BadClient, $attribute->line, "client=\"load|idle|visible\" is for components with <Client>");
                }
                continue;
            }
            $prop = $component['props'][$name] ?? null;
            if ($prop === null || isset($passed[$name])) {
                $this->fail(Code::BadProp, $attribute->line, "<$tag> has no prop '$name', or it is repeated");
            }
            $passed[$name] = true;

            $value = $attribute->value;
            $accepts = match (true) {
                $value === null => '/\b(bool|true|mixed)\b/i',
                is_array($value) => '/\b(string|mixed)\b/i',
                default => null,
            };
            if ($accepts && !preg_match($accepts, $prop->type)) {
                $this->fail(Code::BadProp, $attribute->line, "Prop '$name' of <$tag> is {$prop->type}; pass it with {}");
            }
            $this->write(var_export($name, true) . ' => ' . ($value === null ? 'true' : $this->value($value)) . ', ', $attribute->line);
        }
        foreach ($component['props'] as $name => $prop) {
            if ($prop->default === null && !isset($passed[$name])) {
                $this->fail(Code::BadProp, $element->line, "<$tag> requires prop '$name'");
            }
        }

        $this->write('], [');
        foreach ($this->slotContent($element) as $name => $nodes) {
            if (!in_array((string) $name, $component['slots'], true)) {
                $this->fail(Code::BadProp, $element->line, "<$tag> has no '$name' slot");
            }
            $variables = array_map(fn ($v) => "\$$v", array_keys($this->scope ?? []));
            $use = $variables ? ' use (' . implode(', ', $variables) . ')' : '';
            $this->write(var_export((string) $name, true) . " => function ()$use {");
            $this->nodes($nodes);
            $this->write('}, ');
        }
        $this->write('], ' . var_export($when, true) . ');');
    }

    /** @return array<string, list<object>> the children of a component, by the slot they fill */
    private function slotContent(Element $element): array
    {
        $slots = [];
        $rest = [];
        foreach ($element->children as $child) {
            $isTemplate = $child instanceof Element && $child->tag === 'template';
            $name = $isTemplate ? $this->staticAttribute($child, 'slot') : null;
            if ($name === null) {
                $this->rejectNestedSlotTemplates($child);
                $rest[] = $child;
            } else {
                $slots[$name] = [...$slots[$name] ?? [], ...$child->children];
            }
        }
        if (array_filter($rest, fn ($node) => !$node instanceof Text || trim($node->text) !== '')) {
            $slots['default'] = [...$rest, ...$slots['default'] ?? []];
        }

        return $slots;
    }

    private function rejectNestedSlotTemplates(object $node): void
    {
        $children = match (true) {
            $node instanceof IfBlock => array_merge(...array_column($node->branches, 1)),
            $node instanceof EachBlock => $node->children,
            default => [],
        };
        foreach ($children as $child) {
            if ($child instanceof Element && $child->tag === 'template' && $this->staticAttribute($child, 'slot') !== null) {
                $this->fail(Code::BadMarkup, $child->line, '<template slot> must sit directly inside the component');
            }
            $this->rejectNestedSlotTemplates($child);
        }
    }

    private function slot(Element $element): void
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->name !== 'name') {
                $this->fail(Code::BadAttribute, $attribute->line, '<slot> only takes name');
            }
        }
        $name = var_export($this->staticAttribute($element, 'name') ?? 'default', true);
        $this->write("if (!\$this->__slot($name)) {", $element->line);
        $this->nodes($element->children);
        $this->write('}');
    }

    private function staticAttribute(Element $element, string $name): ?string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->name !== $name) {
                continue;
            }
            $value = $attribute->value;
            if (!is_array($value) || array_filter($value, fn ($part) => $part instanceof Expr)) {
                $code = $name === 'client' ? Code::BadClient : Code::BadAttribute;
                $this->fail($code, $attribute->line, "'$name' must be a fixed name");
            }

            return $this->decode(implode('', $value));
        }

        return null;
    }

    /** PHP for an attribute value that contains code, or for fixed text passed to a component. */
    private function value(Expr|array $value): string
    {
        if ($value instanceof Expr) {
            return $this->expr($value->code, $value->line);
        }
        if (!array_filter($value, fn ($part) => $part instanceof Expr)) {
            return var_export($this->decode(implode('', $value)), true);
        }

        return implode(' . ', array_map(
            fn ($part) => $part instanceof Expr
                ? self::ESCAPE . '::str(' . $this->expr($part->code, $part->line) . ')'
                : var_export($this->decode($part), true),
            $value
        ));
    }

    /** Parenthesized, after checking that it reads only variables that exist. */
    private function expr(string $code, int $line): string
    {
        if ($this->scope !== null) {
            foreach (Php::unknownVariables($code, $this->scope) as $variable) {
                // Not thrown: what follows, a loop's variables included, is still worth checking.
                $this->collect(CompileError::at(Code::UnknownVariable, $this->file, $line, "Unknown variable \$$variable"));
            }
        }

        return "($code)";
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
                $i === 0 => 'if ' . $this->expr($condition, $line) . ' {',
                $condition === null => '} else {',
                default => "} elseif " . $this->expr($condition, $line) . ' {',
            };
            $this->write($head, $condition === null ? 0 : $line);
            $this->nodes($children);
        }
        $this->write('}');
    }

    private function each(EachBlock $block): void
    {
        $as = ($block->key ? "$block->key => " : '') . $block->value;
        $items = $this->expr($block->items, $block->line);
        $this->write("foreach ($items as $as) {", $block->line);
        $outer = $this->scope;
        if ($outer !== null) {
            foreach (array_filter([$block->key, $block->value]) as $variable) {
                $name = substr($variable, 1);
                if (isset($this->scope[$name])) {
                    $this->fail(Code::ReservedName, $block->line, "$variable is already a variable here");
                }
                $this->scope[$name] = true;
            }
        }
        $this->nodes($block->children);
        $this->scope = $outer;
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
