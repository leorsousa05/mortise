<?php
namespace Mortise\Live;

use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\Emitter as Markup;
use Mortise\Compiler\MarkupParser;
use Mortise\Compiler\Node\Attribute;
use Mortise\Compiler\Node\EachBlock;
use Mortise\Compiler\Node\Element;
use Mortise\Compiler\Node\Expr;
use Mortise\Compiler\Node\IfBlock;
use Mortise\Compiler\Node\Text;
use Mortise\Runtime\Escape;
use Mortise\Runtime\Islands;

/**
 * One walk over a live component's markup writes both halves: the PHP that renders the first view,
 * and the JavaScript that keeps it up to date. An element that changes carries data-m="N"; a text
 * that changes sits between <!--m:N--> and <!--/m-->; list rows between <!--e:N--> and <!--/e-->.
 */
final class Emitter
{
    private const LIVE = '\\' . Render::class;
    private const OPS = '\\' . Ops::class . '::';
    private const KEYS = ['enter', 'escape', 'space', 'up', 'down'];

    private int $next = 0;
    /** What the last node looks like without its values. */
    private string $blank = '';
    /** @var array<string, \Mortise\Diagnostic> */
    private array $errors = [];
    /** @var array<string, string> PHP of each event, by "id:name" */
    private array $events = [];
    /** @var array<string, true> the events written with on:, and those with .prevent */
    private array $written = [];
    private array $prevented = [];
    /** @var list<string> item variables of the loops around, outermost first, as PHP that finds the row */
    private array $rows = [];
    /** @var list<array{value: string}> the <select> elements around */
    private array $selects = [];

    private function __construct(
        private readonly string $file,
        private readonly Types $types,
        private readonly string $language,
        private readonly ?string $mark,
        private readonly Element $root,
    ) {}

    /**
     * @param list<object> $nodes the markup; $root is its one element
     * @param list<string> $server names that <Server> declares
     * @return array{render: string, members: string, module: string}
     */
    public static function compile(
        LiveBlock $block,
        int $blockLine,
        array $nodes,
        Element $root,
        string $file,
        array $server,
        string $language = 'en',
        ?string $mark = null,
    ): array {
        $types = Types::of($block, $file);
        $emitter = new self($file, $types, $language, $mark, $root);
        foreach ($block->fromServer as $name => $shape) {
            if (!in_array($name, $server, true)) {
                $emitter->error($blockLine, "fromServer '$name' is not a value of <Server>: declare prop $name there");
            }
        }
        [$html, $parts] = $emitter->nodes($nodes);

        $problems = [...array_values($emitter->errors), ...$types->problems()];
        if ($problems) {
            throw CompileError::all($problems);
        }

        return [
            ...$emitter->php($block, $html),
            'module' => $emitter->module($block, $parts),
        ];
    }

    /** @return array{render: string, members: string} */
    private function php(LiveBlock $block, string $html): array
    {
        $values = '';
        foreach ($block->fromServer as $name => $shape) {
            $values .= "\$l_$name = array_key_exists('$name', \$this->__live) ? \$this->__live['$name'] : (" . self::shape($shape) . ")->pick(\$this->$name); ";
        }
        foreach ($block->state as $name => [$value]) {
            $values .= "\$l_$name = array_key_exists('$name', \$this->__live) ? \$this->__live['$name'] : " . $this->toPhp($value) . '; ';
        }
        foreach ($block->computed as $name => $value) {
            $values .= "\$l_$name = " . $this->toPhp($value) . '; ';
        }

        $data = implode(', ', array_map(fn ($name) => "'$name' => \$l_$name", array_keys($block->fromServer)));
        $render = $values . '$__data = [' . $data . ']; ' . $html;

        // What "mortise test" does instead of a browser: one event, on the state it keeps.
        $all = array_keys($block->fromServer + $block->state + $block->computed);
        $references = [...array_map(fn ($n) => "&\$l_$n", $all), ...array_map(fn ($n) => "&\$a_$n", array_keys($block->actions))];
        $use = $references ? ' use (' . implode(', ', $references) . ')' : '';
        $actions = '';
        foreach ($block->actions as $name => [$params, $statement]) {
            $list = implode(', ', array_map(fn ($p) => "\$l_$p = null", $params));
            $actions .= "\$a_$name = function ($list)$use { " . ToPhp::statements([$statement], $this->language) . '}; ';
        }
        $cases = '';
        foreach ($this->events as $key => $code) {
            $cases .= "case '$key': $code break; ";
        }
        $state = implode(', ', array_map(fn ($n) => "'$n' => \$l_$n", array_keys($block->fromServer + $block->state)));
        $members = 'public array $__live = []; public const PREVENTS = ' . var_export(array_keys($this->prevented), true) . '; '
            . "public function __event(string \$__event, array \$__rows, ?string \$__value = null): bool { $values$actions"
            . "switch (\$__event) { {$cases}default: return false; } "
            . "\$this->__live = [$state]; return true; } ";

        return ['render' => $render, 'members' => $members];
    }

    private function module(LiveBlock $block, array $parts): string
    {
        $code = '';
        foreach ($block->fromServer as $name => $shape) {
            $code .= "  let l_$name = context.data.$name;\n";
        }
        foreach ($block->state as $name => [$value]) {
            $code .= "  let l_$name = " . ToJs::expression($value, $this->language) . ";\n";
        }
        $update = '';
        foreach ($block->computed as $name => $value) {
            $code .= "  let l_$name;\n";
            $update .= "    l_$name = " . ToJs::expression($value, $this->language) . ";\n";
        }
        foreach ($block->actions as $name => [$params, $statement]) {
            $list = implode(', ', array_map(fn ($p) => "l_$p = null", $params));
            $code .= "  const a_$name = ($list) => { " . ToJs::statements([$statement], $this->language) . "};\n";
        }
        $body = $code . "  const update = () => {\n$update  };\n"
            . '  live(el, ops, context, ' . json_encode($this->file, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . ", update, [\n" . implode('', array_map(fn ($part) => "    $part,\n", $parts)) . "  ]);\n";

        $ops = basename(Islands::url('ops.js', self::opsSource()));
        $live = basename(Islands::url('live.js', self::runtimeSource()));

        return "import * as ops from './$ops';\nimport { live } from './$live';\n\nexport function mount(el, context) {\n$body}\n";
    }

    /**
     * @param list<object> $nodes
     * @return array{string, list<string>} PHP that prints them, and the parts of the module that change them
     */
    private function nodes(array $nodes): array
    {
        $php = $blank = '';
        $parts = [];
        foreach ($nodes as $node) {
            try {
                $this->blank = '';
                [$one, $more] = match (true) {
                    $node instanceof Text => [$this->literal($this->blank = $node->text), []],
                    $node instanceof Expr => $this->text($node),
                    $node instanceof Element => $this->element($node),
                    $node instanceof EachBlock => $this->each($node),
                    $node instanceof IfBlock => $this->fail($node->line, '{#if} is not in live components yet: hide the element instead, with hidden={…}'),
                };
                $php .= $one;
                $blank .= $this->blank;
                array_push($parts, ...$more);
            } catch (CompileError $e) {
                foreach ($e->diagnostics as $d) {
                    $this->errors["$d->line $d->message"] = $d;
                }
            }
        }

        $this->blank = $blank;

        return [$php, $parts];
    }

    private function literal(string $text): string
    {
        return $text === '' ? '' : 'echo ' . var_export($text, true) . ';';
    }

    private function parse(Expr $expr): Node
    {
        if ($expr->raw) {
            $this->fail($expr->line, '{@html} is not allowed in a live component: put it in a plain component');
        }

        return Parser::expression($expr->code, $this->file, $expr->line);
    }

    /** A value that will be shown as text. */
    private function shown(Expr $expr): Node
    {
        $node = $this->parse($expr);
        $kind = $this->types->value($node)->kind;
        if (in_array($kind, ['bool', 'list', 'record'], true)) {
            $this->fail($expr->line, "A $kind cannot be printed: choose a text with ? :, or print one of its values");
        }

        return $node;
    }

    private function toPhp(Node $node): string
    {
        return ToPhp::expression($node, $this->language);
    }

    private function toJs(Node $node): string
    {
        return ToJs::expression($node, $this->language);
    }

    private function text(Expr $expr): array
    {
        $node = $this->shown($expr);
        $id = ++$this->next;
        $php = "echo '<!--m:$id-->', " . self::LIVE . '::text(' . $this->toPhp($node) . "), '<!--/m-->';";

        $this->blank = "<!--m:$id--><!--/m-->";

        return [$php, ["['text', $id, () => {$this->toJs($node)}, $expr->line]"]];
    }

    private function element(Element $element): array
    {
        $tag = $element->tag;
        $lower = strtolower($tag);
        if ($tag === 'slot' || ctype_upper($tag[0])) {
            $this->fail($element->line, "<$tag> is not in live components yet: write its elements here, or use this component beside <$tag>");
        }
        $names = array_map(fn (Attribute $a) => strtolower($a->name), $element->attributes);
        $id = $this->next + 1;
        $parts = [];
        $open = "<$tag" . ($this->mark !== null && !in_array($lower, Markup::UNSTYLED, true) ? " $this->mark" : '');
        $php = $this->literal($open);
        if (in_array($lower, ['table', 'svg', 'g'], true) && array_filter($element->children, fn ($n) => $n instanceof EachBlock)) {
            $this->fail($element->line, "{#each} cannot sit directly in <$tag>" . ($lower === 'table' ? ': put the rows in <tbody>' : ''));
        }
        $content = null;
        if ($element === $this->root) {
            $php .= 'echo $this->__island($__data);';
        }
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ($element === $this->root && preg_match('/^data-(island|when|props|m)$/', $name)) {
                $this->fail($attribute->line, "{$attribute->name} is set by the component itself");
            }
            if (str_starts_with($name, 'on:')) {
                $parts[] = $this->event($attribute, $id);
            } elseif ($name === 'bind:value') {
                [$bind, $attr, $content] = $this->bind($element, $attribute, $id);
                $parts[] = $bind;
                $php .= $attr;
            } elseif (str_starts_with($name, 'bind:')) {
                $this->fail($attribute->line, "{$attribute->name} is not there yet: only bind:value");
            } elseif ($name === 'data-m') {
                $this->fail($attribute->line, 'data-m is set by the component itself');
            } else {
                [$one, $part] = $this->attribute($lower, $attribute, $names, $id);
                $php .= $one;
                if ($part !== null) {
                    $parts[] = $part;
                } else {
                    $open .= $this->static($attribute);
                }
            }
        }
        if ($lower === 'option' && $this->selects) {
            $php .= $this->selected($element);
        }

        // Comments would show as text here, so the element itself is what changes.
        $raw = in_array($lower, ['textarea', 'title'], true) && array_filter($element->children, fn ($n) => $n instanceof Expr);
        if ($raw) {
            $pieces = array_map(fn ($n) => match (true) {
                $n instanceof Text => [$this->literal($n->text), json_encode(html_entity_decode($n->text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), JSON_THROW_ON_ERROR)],
                $n instanceof Expr => (function () use ($n) {
                    $node = $this->shown($n);

                    return ['echo ' . self::LIVE . "::text({$this->toPhp($node)});", "ops.print({$this->toJs($node)})"];
                })(),
                default => $this->fail($element->line, "<$tag> holds text only"),
            }, $element->children);
            $content = implode('', array_column($pieces, 0));
            $parts[] = "['content', $id, () => " . implode(' + ', array_column($pieces, 1)) . ", $element->line]";
        }

        if ($parts) {
            $this->next++;
            $php .= $this->literal(" data-m=\"$id\"");
            $open .= " data-m=\"$id\"";
        }
        $php .= $this->literal('>');
        if ($lower === 'select' && isset($this->selects[$id])) {
            $bound = $this->selects[$id];
        }
        $inside = '';
        if ($content !== null) {
            $php .= $content;
        } else {
            [$children, $more] = $this->nodes($element->children);
            $inside = $this->blank;
            $php .= $children;
            array_push($parts, ...$more);
        }
        unset($this->selects[$id]);
        if (!in_array($tag, MarkupParser::VOID, true)) {
            $php .= $this->literal("</$tag>");
            $inside .= "</$tag>";
        }
        $this->blank = "$open>$inside";

        return [$php, $parts];
    }

    /** @param list<string> $names */
    private function attribute(string $tag, Attribute $attribute, array $names, int $id): array
    {
        [$name, $value, $line] = [$attribute->name, $attribute->value, $attribute->line];
        $lower = strtolower($name);
        if (!preg_match('/^[A-Za-z_:@][\w:.\-]*$/', $name) || count(array_keys($names, $lower, true)) > 1) {
            $this->fail($line, "Invalid or repeated attribute '$name'");
        }
        if ($value === null) {
            return [$this->literal(" $name"), null];
        }
        $url = Markup::isUrl($tag, $lower);
        $parts = $value instanceof Expr ? [$value] : $value;
        if (!array_filter($parts, fn ($part) => $part instanceof Expr)) {
            $text = html_entity_decode(implode('', $parts), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($url && !Escape::safeUrl($text)) {
                $this->fail($line, "Unsafe URL in $name");
            }

            return [$this->literal(Escape::attr($name, $text)), null];
        }
        if (str_starts_with($lower, 'on')) {
            $this->fail($line, "Write on:" . substr($lower, 2) . "={…} in a live component, not $name");
        }
        if (Markup::forbidden($tag, $lower, $names, $tag === 'link')) {
            $this->fail($line, "{} is not allowed in $name on <$tag>");
        }

        if ($value instanceof Expr) {
            $node = $this->parse($value);
            if (in_array($this->types->value($node)->kind, ['list', 'record'], true)) {
                $this->fail($line, "$name takes a text, a number or true/false");
            }
            [$php, $js] = [$this->toPhp($node), $this->toJs($node)];
        } else {
            $pieces = array_map(function ($part) use ($line) {
                if (!$part instanceof Expr) {
                    $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                    return [var_export($text, true), json_encode($text, JSON_THROW_ON_ERROR)];
                }
                $node = $this->shown($part);

                return [self::OPS . "print({$this->toPhp($node)})", "ops.print({$this->toJs($node)})"];
            }, $parts);
            [$php, $js] = [implode(' . ', array_column($pieces, 0)), implode(' + ', array_column($pieces, 1))];
        }

        return [
            'echo ' . self::LIVE . '::' . ($url ? 'url' : 'attr') . '(' . var_export($name, true) . ", $php);",
            "['attr', $id, " . json_encode($name, JSON_THROW_ON_ERROR) . ', ' . ($url ? 'true' : 'false') . ", () => $js, $line]",
        ];
    }

    private function event(Attribute $attribute, int $id): string
    {
        $mods = explode('.', substr($attribute->name, 3));
        $event = array_shift($mods);
        $value = $attribute->value;
        if (!preg_match('/^[a-z]+$/', $event) || !$value instanceof Expr) {
            $this->fail($attribute->line, "Write on:click={…}, with what it does between the braces");
        }
        foreach ($mods as $mod) {
            if ($mod !== 'prevent' && !(str_starts_with($event, 'key') && in_array($mod, self::KEYS, true))) {
                $this->fail($attribute->line, "on:$event has no .$mod: there are .prevent, and for keys ." . implode(', .', self::KEYS));
            }
        }
        $statements = Parser::statements($value->code, $this->file, $value->line);
        foreach ($statements as $statement) {
            $this->types->event($statement);
        }
        $key = "$id:$event";
        if (isset($this->written[$key])) {
            $this->fail($attribute->line, "on:$event is written twice");
        }
        $this->written[$key] = true;
        if (in_array('prevent', $mods, true)) {
            $this->prevented[$key] = true;
        }
        // After a bind:value of the same field, in the order of the attributes, as the browser runs them.
        $this->events[$key] = ($this->events[$key] ?? '') . implode('', $this->rows) . ToPhp::statements($statements, $this->language);

        return "['on', $id, '$event', " . json_encode($mods) . ', () => { ' . ToJs::statements($statements, $this->language) . "}, $attribute->line]";
    }

    /** @return array{string, string, ?string} the part, the attribute PHP prints, and the content of a <textarea> */
    private function bind(Element $element, Attribute $attribute, int $id): array
    {
        $tag = strtolower($element->tag);
        $value = $attribute->value;
        if (!in_array($tag, ['input', 'textarea', 'select'], true) || !$value instanceof Expr) {
            $this->fail($attribute->line, 'Write bind:value={name} on <input>, <textarea> or <select>');
        }
        foreach ($element->attributes as $other) {
            if (strtolower($other->name) === 'value' || (strtolower($other->name) === 'type' && in_array($other->value, [['checkbox'], ['radio'], ['file']], true))) {
                $this->fail($other->line, 'bind:value sets the value itself, of text and number fields');
            }
        }
        $target = $this->parse($value);
        $field = $target->type === 'op' && $target->value === 'get' && $target->args[0]->type === 'name' && $target->args[1]->type === 'literal';
        if ($target->type !== 'name' && !$field) {
            $this->fail($attribute->line, 'bind:value takes a state value, or a field of one such as item.qty');
        }
        $kind = $this->types->value($target)->kind;
        if (!in_array($kind, ['text', 'number', 'any'], true)) {
            $this->fail($attribute->line, "bind:value needs a text or a number, not $kind");
        }
        $written = new Node('name', '__value', line: $attribute->line);
        $this->types->event(new Node('assign', '=', [$target, $written], $attribute->line), ['__value' => new Shape('any')]);

        $assign = new Node('assign', '=', [$target, $written], $attribute->line);
        $this->events["$id:input"] = ($this->events["$id:input"] ?? '') . implode('', $this->rows)
            . ($kind === 'number' ? '$l___value = is_numeric($__value) ? (float) $__value : null; ' : '$l___value = $__value; ')
            . ToPhp::statements([$assign], $this->language);
        $number = $kind === 'number' ? 'true' : 'false';
        $part = "['bind', $id, $number, () => {$this->toJs($target)}, (l___value) => { " . ToJs::statements([$assign], $this->language) . "}, $attribute->line]";

        $printed = self::OPS . "print({$this->toPhp($target)})";
        if ($tag === 'textarea') {
            return [$part, '', 'echo ' . self::LIVE . "::text({$this->toPhp($target)});"];
        }
        if ($tag === 'select') {
            $this->selects[$id] = $printed;

            return [$part, '', null];
        }

        return [$part, "echo \\" . Escape::class . "::attr('value', $printed);", null];
    }

    /** Which option of a bound <select> the first view shows. */
    private function selected(Element $option): string
    {
        foreach ($option->attributes as $attribute) {
            if ($attribute->name === 'value' && is_array($attribute->value) && !array_filter($attribute->value, fn ($p) => $p instanceof Expr)) {
                $value = var_export(html_entity_decode(implode('', $attribute->value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);

                return 'if (' . end($this->selects) . " === $value) { echo ' selected'; }";
            }
        }
        $this->fail($option->line, 'An <option> of a bound <select> needs a fixed value="…"');
    }

    private function each(EachBlock $block): array
    {
        $rows = array_values(array_filter($block->children, fn ($n) => !$n instanceof Text || trim($n->text) !== ''));
        if (count($rows) !== 1 || !$rows[0] instanceof Element) {
            $this->fail($block->line, '{#each} in a live component repeats one element: wrap the rows in it');
        }
        [$items, $name, $key] = [$block->items, $block->value, $block->key];
        $list = Parser::expression($items, $this->file, $block->line);
        $shape = $this->types->value($list);
        if (!in_array($shape->kind, ['list', 'any'], true)) {
            $this->fail($block->line, "{#each} needs a list, not {$shape->kind}");
        }
        $item = $shape->item ?? new Shape('any');
        $this->types->enter($name, $item, $block->line);
        try {
            $keyNode = Parser::expression((string) $key, $this->file, $block->line);
            if (!in_array($this->types->value($keyNode)->kind, ['number', 'text', 'any', 'null'], true)) {
                $this->fail($block->line, "The brackets of {#each} need a number or a text that tells the rows apart, such as ($name.id)");
            }
            $id = ++$this->next;
            $around = $this->rows;
            $this->rows[] = "\$l_$name = " . self::OPS . "items({$this->toPhp($list)})[\$__rows[" . count($around) . ']] ?? null; ';
            [$php, $parts] = $this->nodes($rows);
            $template = $this->blank;
            $this->rows = $around;
        } finally {
            $this->types->leave();
        }
        $this->blank = "<!--e:$id--><!--/e-->";
        $keys = "\$__keys$id";
        $php = "echo '<!--e:$id-->'; $keys = []; foreach (" . self::OPS . "items({$this->toPhp($list)}) as \$l_$name) { "
            . self::LIVE . "::key($keys, {$this->toPhp($keyNode)}); $php } echo '<!--/e-->';";
        $part = "['each', $id, () => {$this->toJs($list)}, (l_$name) => {$this->toJs($keyNode)}, "
            . json_encode($template, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . ", (l_$name) => [(value) => { l_$name = value; }, [" . implode(', ', $parts) . "]], $block->line]";

        return [$php, [$part]];
    }

    /** A fixed attribute, as the template of a row has it; "on:" and "bind:" are not HTML. */
    private function static(Attribute $attribute): string
    {
        $value = $attribute->value;
        if ($value === null) {
            return " {$attribute->name}";
        }

        return $value instanceof Expr || array_filter($value, fn ($p) => $p instanceof Expr) ? ''
            : Escape::attr($attribute->name, html_entity_decode(implode('', $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function opsSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/live/ops.js');
    }

    public static function runtimeSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/live/runtime.js');
    }

    private static function shape(Shape $shape): string
    {
        $item = $shape->item === null ? 'null' : self::shape($shape->item);
        $fields = implode(', ', array_map(fn ($name, $field) => var_export($name, true) . ' => ' . self::shape($field), array_keys($shape->fields), $shape->fields));

        return 'new \\' . Shape::class . "('{$shape->kind}', $item, [$fields])";
    }

    private function error(int $line, string $message): void
    {
        $this->errors["$line $message"] = CompileError::at(Code::LiveSyntax, $this->file, $line, $message)->diagnostics[0];
    }

    private function fail(int $line, string $message): never
    {
        throw CompileError::at(Code::LiveSyntax, $this->file, $line, $message);
    }
}
