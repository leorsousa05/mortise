<?php
namespace Mortise\Live;

use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\ComponentMap;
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
    /** @var array<string, list<string>> PHP of each handler of an event, by "id:name" */
    private array $events = [];
    /** @var array<string, string> PHP that finds the rows of an event's element */
    private array $finds = [];
    /** @var array<string, true> the events written with on:, and those with .prevent */
    private array $written = [];
    private array $prevented = [];
    /** @var list<string> item variables of the loops around, outermost first, as PHP that finds the row */
    private array $rows = [];
    /** @var list<array{value: string}> the <select> elements around */
    private array $selects = [];
    /** @var array<int, int> how many blocks are around each bound <select> */
    private array $depths = [];

    /** @var array<string, Node> the list of each {#each} around, by the name of its row */
    private array $items = [];

    private bool $byRow = false;
    /** @var list<list<Node>> what decides which rows and branches show, for each {#if} and {#each} around */
    private array $blocks = [];
    /** @var array<string, true> the fromServer values that printed content depends on */
    private array $fixed = [];
    /** @var array<string, array{string, int}> the fields that printed content shows, with its tag and line */
    private array $read = [];
    /** @var list<string> the key of each loop around, as PHP variables */
    private array $keys = [];
    /** @var array<string, string> module of each live component held, by its name */
    private array $imports = [];
    /** @var array<string, true> classes of every live component held, at any depth */
    private array $nested = [];
    /** Why a browser could not build this one from nothing. */
    private ?string $needs = null;

    private function __construct(
        private readonly string $file,
        private readonly Types $types,
        private readonly string $language,
        private readonly ?string $mark,
        private readonly Element $root,
        private readonly ?\Closure $find,
        private readonly LiveBlock $block,
        private readonly ?ComponentMap $map,
    ) {}

    /**
     * @param list<object> $nodes the markup; $root is its one element
     * @param list<string> $server names that <Server> declares
     * @param ?\Closure(string): ?array $find a live component by its tag
     * @return array{render: string, members: string, module: string, blank: string, fromServer: array<string, Shape>,
     *   props: array, emits: array<string, Shape>, nested: array<string, true>, needs: ?string,
     *   fixed: array<string, true>, read: array<string, array{string, int}>}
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
        ?\Closure $find = null,
        ?ComponentMap $map = null,
    ): array {
        $types = Types::of($block, $file);
        $emitter = new self($file, $types, $language, $mark, $root, $find, $block, $map);
        foreach ($block->fromServer as $name => $shape) {
            if (!in_array($name, $server, true)) {
                $emitter->error($blockLine, "fromServer '$name' is not a value of <Server>: declare prop $name there");
            }
        }
        [$html, $parts] = $emitter->nodes($nodes);

        // Seen only now: the event may be written after what PHP printed.
        foreach (array_intersect_key($emitter->read, $types->changed) as $field => [$tag, $line]) {
            $emitter->error($line, "'$field' of a row changes here, and <$tag> is printed once: pass only the fields it shows, or write its elements here");
        }
        $problems = [...array_values($emitter->errors), ...$types->problems()];
        if ($problems) {
            throw CompileError::all($problems);
        }

        return [
            ...$emitter->php($block, $html),
            'module' => $emitter->module($block, $parts),
            'blank' => $emitter->blank,
            'fromServer' => $block->fromServer,
            'emits' => $types->emits,
            'nested' => $emitter->nested,
            'needs' => $emitter->needs,
            'fixed' => $emitter->fixed,
            'read' => $emitter->read,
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
        foreach ($block->shared as $name => [$value]) {
            $values .= "\$l_$name = \$this->__shared('$name', " . $this->toPhp($value) . '); ';
        }
        $computed = '';
        foreach ($block->fetch as $name => [$address, $shape]) {
            $computed .= "[\$l_$name, \$loading_$name, \$error_$name] = \$this->__fetched('$name', " . $this->toPhp($address) . ', ' . self::shape($shape) . '); ';
        }
        foreach ($block->computed as $name => $value) {
            $computed .= "\$l_$name = " . $this->toPhp($value) . '; ';
        }
        $values .= $computed;

        $data = implode(', ', array_map(fn ($name) => "'$name' => \$l_$name", array_keys($block->fromServer)));
        $state = implode(', ', array_map(fn ($n) => "'$n' => \$l_$n", array_keys($block->fromServer + $block->state)));
        // Children are kept from one render to the next; one that is not printed again is gone.
        $render = '$this->__before = $this->__children; $this->__children = []; ' . $values . '$__data = [' . $data . ']; ' . $html
            . " \$this->__live = [$state];";

        // What "mortise test" does instead of a browser: one event, on the state it keeps.
        $all = array_keys($block->fromServer + $block->state + $block->shared + $block->fetch + $block->computed);
        $references = [...array_map(fn ($n) => "&\$l_$n", $all), ...array_map(fn ($n) => "&\$a_$n", array_keys($block->actions))];
        foreach (array_keys($block->fetch) as $name) {
            array_push($references, "&\$loading_$name", "&\$error_$name");
        }
        $use = $references ? ' use (' . implode(', ', $references) . ')' : '';
        $actions = '';
        foreach ($block->actions as $name => [$params, $statement]) {
            $list = implode(', ', array_map(fn ($p) => "\$l_$p = null", $params));
            $actions .= "\$a_$name = function ($list)$use { " . ToPhp::statements([$statement], $this->language) . '}; ';
        }
        $cases = '';
        foreach ($this->events as $key => $handlers) {
            $cases .= "case '$key': {$this->finds[$key]}" . implode($computed, $handlers) . ' break; ';
        }
        $nested = implode(', ', array_map(fn ($class) => var_export($class, true), array_keys($this->nested)));
        $share = implode('', array_map(fn ($n) => "\$this->__share('$n', \$l_$n); ", array_keys($block->shared)));
        $members = "public const NESTED = [$nested]; public const PREVENTS = " . var_export(array_keys($this->prevented), true) . '; '
            . "public function __event(string \$__event, array \$__rows, mixed \$__value = null): bool { $values$actions"
            . "switch (\$__event) { {$cases}default: return false; } "
            . "\$this->__live = [$state]; {$share}return true; } ";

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
        $shared = [];
        foreach ($block->shared as $name => [$value, $shape]) {
            $first = ToJs::expression($value, $this->language);
            $code .= "  let l_$name = $first;\n";
            $shared[] = "['$name', " . json_encode(self::plain($shape), JSON_THROW_ON_ERROR) . ", $first, () => l_$name, (value) => { l_$name = value; }" . (isset($block->saved[$name]) ? ', true]' : ']');
        }
        $update = '';
        $file = json_encode($this->file, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ($block->fetch as $name => [$address, $shape]) {
            $code .= "  let l_$name = null, loading_$name = false, error_$name = false;\n"
                . "  const ask_$name = asker(el, context, $file, '$name', " . json_encode(self::plain($shape), JSON_THROW_ON_ERROR)
                . ", (value, loading, error) => { l_$name = value; loading_$name = loading; error_$name = error; }, () => show());\n";
            $update .= "    ask_$name(" . ToJs::expression($address, $this->language) . ");\n";
        }
        foreach ($block->computed as $name => $value) {
            $code .= "  let l_$name;\n";
            $update .= "    l_$name = " . ToJs::expression($value, $this->language) . ";\n";
        }
        foreach ($block->actions as $name => [$params, $statement]) {
            $list = implode(', ', array_map(fn ($p) => "l_$p = null", $params));
            $code .= "  const a_$name = ($list) => { " . ToJs::statements([$statement], $this->language) . "};\n";
        }
        if ($block->fromServer) {
            // A parent passes its values again whenever it renders; a name left out keeps what it has.
            $names = implode(', ', array_map(fn ($name) => "$name: l_$name = l_$name", array_keys($block->fromServer)));
            $update = "    if (data) ({ $names } = data);\n$update";
        }
        $body = $code . "  const update = (data) => {\n$update  };\n"
            . ($block->fetch ? '  const show = live(' : '  return live(') . 'el, ops, context, ' . $file
            . ", update, [\n" . implode('', array_map(fn ($part) => "    $part,\n", $parts))
            . '  ]' . ($shared ? ', [' . implode(', ', $shared) . ']' : '') . ");\n" . ($block->fetch ? "  return show;\n" : '');

        $ops = basename(Islands::url('ops.js', self::opsSource()));
        $live = basename(Islands::url('live.js', self::runtimeSource()));

        if ($block->fetch) {
            $live .= "';\nimport { asker } from './" . basename(Islands::url('fetch.js', self::fetchSource()));
        }
        foreach ($this->imports as $name => $file) {
            $live .= "';\nimport { mount as c_$name } from './$file";
        }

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
                    $node instanceof IfBlock => $this->if($node),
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

        return $this->block->read(Parser::expression($expr->code, $this->file, $expr->line));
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
            return $this->component($element);
        }
        $names = array_map(fn (Attribute $a) => strtolower($a->name), $element->attributes);
        $id = $this->next + 1;
        $parts = [];
        $open = "<$tag" . ($this->mark !== null && !in_array($lower, Markup::UNSTYLED, true) ? " $this->mark" : '');
        $php = $this->literal($open);
        if (in_array($lower, ['table', 'svg', 'g'], true) && array_filter($element->children, fn ($n) => $n instanceof EachBlock || $n instanceof IfBlock)) {
            $this->fail($element->line, "{#each} and {#if} cannot sit directly in <$tag>" . ($lower === 'table' ? ': put the rows in <tbody>' : ''));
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
            } elseif ($name === 'bind:checked') {
                [$bind, $attr] = $this->check($element, $attribute, $id);
                $parts[] = $bind;
                $php .= $attr;
            } elseif ($name === 'bind:group') {
                [$bind, $attr] = $this->group($element, $attribute, $id);
                $parts[] = $bind;
                $php .= $attr;
            } elseif (str_starts_with($name, 'bind:')) {
                $this->fail($attribute->line, "There is no {$attribute->name}: there are bind:value, bind:checked and bind:group");
            } elseif ($name === 'data-m' || $name === 'data-live') {
                $this->fail($attribute->line, "$name is set by the component itself");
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

    /** A live component inside this one: it is handed values, and says what happened with emit(). */
    private function component(Element $element): array
    {
        [$tag, $line] = [$element->tag, $element->line];
        $child = $this->live($tag);
        if ($child === null) {
            return $this->printed($element);
        }
        if (array_filter($element->children, fn ($n) => !$n instanceof Text || trim($n->text) !== '')) {
            $this->fail($line, "<$tag> takes nothing between the tags here: pass what it shows as a prop");
        }
        $id = ++$this->next;
        $php = $js = $hears = $sent = [];
        foreach ($element->attributes as $attribute) {
            $name = $attribute->name;
            $lower = strtolower($name);
            if (str_starts_with($lower, 'on:')) {
                $hears[substr($name, 3)] = $this->heard($tag, $child['emits'], $attribute, $id);
            } elseif ($lower === 'client') {
                $this->fail($attribute->line, "Leave out client= on <$tag>: the outermost live component starts it");
            } elseif (str_starts_with($lower, 'bind:')) {
                $field = substr($name, 5);
                $this->fail($attribute->line, "<$tag> has no $name: pass $field={…}, and have it tell you with emit()");
            } elseif (!isset($child['fromServer'][$name])) {
                $this->fail($attribute->line, "'$name' is not a value <$tag> takes: name it in fromServer of <$tag>");
            } elseif (isset($php[$name])) {
                $this->fail($attribute->line, "'$name' is written twice");
            } elseif ($attribute->value instanceof Expr && ($fetched = $this->pending($this->parse($attribute->value))) !== null) {
                $this->fail($attribute->line, "'$fetched' is null until it arrives: write $name={… ?? []}, or another value to use until then");
            } else {
                [$one, $other, $shape] = $this->passed($attribute);
                $sent[$name] = [$attribute, $shape];
                $this->types->accepts($child['fromServer'][$name], $shape, "'$name' of <$tag>", $attribute->line);
                $php[$name] = "'$name' => $one";
                $js[$name] = "$name: $other";
            }
        }
        foreach ($child['props'] as $name => $prop) {
            if ($prop->default === null && !isset($php[$name])) {
                $this->fail($line, "<$tag> requires prop $name: pass $name={…}");
            }
        }
        $left = array_keys(array_diff_key($child['fromServer'], $php));
        if ($this->blocks) {
            if ($left) {
                $this->fail($line, "<$tag>: pass {$left[0]}={…}: a row made in the browser has no default");
            }
            if ($child['needs'] !== null) {
                $this->still($tag, $line, "<$tag> cannot stand in an {#if} or {#each} that follows '%s': {$child['needs']}");
                $this->needs ??= $child['needs'];
            }
        } else {
            $this->needs ??= $left ? "<$tag> inside it is not passed {$left[0]}" : $child['needs'];
        }
        // What the child has PHP print must not change here either, at any depth.
        foreach ($sent as $name => [$attribute, $shape]) {
            if (isset($child['fixed'][$name])) {
                $this->stays($tag, $attribute, $shape);
            }
        }
        $this->read += $child['read'];
        $this->imports[$tag] = basename($child['url']);
        $this->nested += [$child['class'] => true] + $child['nested'];
        $this->blank = preg_replace('/^<[\w:-]+/', "$0 data-live=\"$id\"", $child['blank'], 1);

        return [
            "echo \$this->__nested($id, [" . implode(', ', $this->keys) . "], " . var_export($child['class'], true) . ", [" . implode(', ', $php) . '], ' . ($child['server'] ? 'true' : 'false') . ');',
            ["['child', $id, c_$tag, () => ({ " . implode(', ', $js) . ' }), { ' . implode(', ', array_map(fn ($name, $code) => "$name: $code", array_keys($hears), $hears)) . " }, $line]"],
        ];
    }

    /** The fetch whose data a value may be, and so null until it arrives. */
    private function pending(Node $node): ?string
    {
        return match ($node->type) {
            'name' => isset($this->block->fetch[$node->value]) ? $node->value
                : (isset($this->block->computed[$node->value]) ? $this->pending($this->block->computed[$node->value]) : null),
            'op' => $node->value === 'get' && $node->args[1]->value !== 'length' ? $this->pending($node->args[0]) : null,
            'cond' => $this->pending($node->args[1]) ?? $this->pending($node->args[2]),
            'coalesce' => $this->pending($node->args[1]),
            default => null,
        };
    }

    private function live(string $tag): ?array
    {
        return $tag === 'slot' || $this->find === null ? null : ($this->find)($tag);
    }

    /** <Image>, a plain component, an island or a slot: PHP prints it once, and the browser leaves it be. */
    private function printed(Element $element): array
    {
        [$tag, $line] = [$element->tag, $element->line];
        if (array_filter($element->children, fn ($n) => !$n instanceof Text || trim($n->text) !== '')) {
            $this->fail($line, "<$tag> takes nothing between the tags here: pass what it shows as a prop, or put <slot /> here and write <$tag> in the page");
        }
        $this->still($tag, $line, "<$tag> cannot stand in an {#if} or {#each} that follows '%s': only PHP can print it. Keep it in the page and hide it with hidden={…}; for a list, loop over the whole fromServer list and hide each row");
        $this->needs ??= "<$tag> inside it is printed by PHP";
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if (str_starts_with($name, 'on:') || str_starts_with($name, 'bind:')) {
                $this->fail($attribute->line, "<$tag> is printed once and says nothing back: put {$attribute->name} on an element around it, or make it a live component that calls emit()");
            }
            $value = $attribute->value;
            $one = function (Expr $expr, string $as) use ($tag, $attribute): Expr {
                $node = $this->parse($expr);
                $this->stays($tag, $attribute, $this->types->value($node), $node);

                return new Expr($as . '(' . $this->toPhp($node) . ')', false, $expr->line);
            };
            if ($value instanceof Expr) {
                $value = $one($value, self::LIVE . '::php');
            } elseif (is_array($value)) {
                $value = array_map(fn ($part) => $part instanceof Expr ? $one($part, self::OPS . 'print') : $part, $value);
            }
            $attributes[] = new Attribute($attribute->name, $value, $attribute->line);
        }
        $markup = Markup::body([new Element($tag, $attributes, [], $line)], $this->file, $this->map ?? new ComponentMap(), null, $line, $this->mark);
        // A picture is one element with no marks of its own, so it can also be a whole row.
        if ($tag === 'Image') {
            return [$markup, []];
        }
        $at = 'serialize([' . implode(', ', [++$this->next, ...$this->keys]) . '])';

        // Printed once however often it renders again, so that a load() of it runs once.
        return ["\$__o = $at; if (!isset(\$this->__once[\$__o])) { ob_start(); try { $markup } finally { \$this->__once[\$__o] = ob_get_clean(); } } "
            . "echo '<!--s-->', \$this->__once[\$__o], '<!--/s-->';", []];
    }

    /** Fails unless every {#if} and {#each} around shows the same for as long as the page is open. */
    private function still(string $tag, int $line, string $message, int $from = 0): void
    {
        foreach (array_slice($this->blocks, $from) as $nodes) {
            foreach ($nodes as $node) {
                if (($name = $this->moves($node, $tag, $line)) !== null) {
                    $this->fail($line, sprintf($message, $name));
                }
            }
        }
    }

    /** Fails unless a value handed to what PHP prints can never change. */
    private function stays(string $tag, Attribute $attribute, Shape $shape, ?Node $node = null): void
    {
        $nodes = $node !== null ? [$node] : array_map(
            fn (Expr $expr) => $this->parse($expr),
            array_filter(is_array($attribute->value) ? $attribute->value : [$attribute->value], fn ($part) => $part instanceof Expr),
        );
        foreach ($nodes as $one) {
            if (($name = $this->moves($one, $tag, $attribute->line)) !== null) {
                $this->fail($attribute->line, "<$tag> is printed once by PHP, so {$attribute->name}={…} cannot follow '$name': write its elements here, or give <$tag> a <Live> block with {$attribute->name} in fromServer");
            }
        }
        $this->whole($shape, $tag, $attribute->line);
    }

    /** A whole list or record shows all its fields, and theirs. */
    private function whole(?Shape $shape, string $tag, int $line): void
    {
        if ($shape?->kind === 'list') {
            $this->whole($shape->item, $tag, $line);
        }
        foreach ($shape?->kind === 'record' ? $shape->fields : [] as $field => $inside) {
            $this->read[$field] ??= [$tag, $line];
            $this->whole($inside, $tag, $line);
        }
    }

    /** The first name in an expression whose value can change in the browser, or null. */
    private function moves(Node $node, string $tag, int $line): ?string
    {
        if ($this->byRow && $node->type === 'name' && isset($this->items[$node->value])) {
            return $this->moves($this->items[$node->value], $tag, $line) === null ? null : $node->value;
        }
        if ($node->type === 'loading' || $node->type === 'error') {
            return $node->value;
        }
        if ($node->type === 'name') {
            $name = $node->value;
            if (isset($this->block->state[$name]) || isset($this->block->shared[$name]) || isset($this->block->fetch[$name])) {
                return $name;
            }
            if (isset($this->block->computed[$name])) {
                return $this->moves($this->block->computed[$name], $tag, $line) === null ? null : $name;
            }
            if (isset($this->block->fromServer[$name])) {
                $this->fixed[$name] = true;
            }

            return null;
        }
        if ($node->type === 'op' && $node->value === 'get' && $node->args[1]->type === 'literal') {
            $this->read[$node->args[1]->value] ??= [$tag, $line];
        }
        foreach ($node->args as $arg) {
            if (($name = $this->moves($arg, $tag, $line)) !== null) {
                return $name;
            }
        }

        return null;
    }

    /** @return array{string, string, Shape} a value written on a component, in PHP, in JavaScript, and its shape */
    private function passed(Attribute $attribute): array
    {
        $value = $attribute->value;
        if ($value === null) {
            return ['true', 'true', new Shape('bool')];
        }
        if ($value instanceof Expr) {
            $node = $this->parse($value);

            return [$this->toPhp($node), $this->toJs($node), $this->types->value($node)];
        }
        $pieces = array_map(function ($part) {
            if ($part instanceof Expr) {
                $node = $this->shown($part);

                return [self::OPS . "print({$this->toPhp($node)})", "ops.print({$this->toJs($node)})"];
            }
            $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return [var_export($text, true), json_encode($text, JSON_THROW_ON_ERROR)];
        }, $value ?: ['']);

        return [implode(' . ', array_column($pieces, 0)), implode(' + ', array_column($pieces, 1)), new Shape('text')];
    }

    /** on:name on a component: runs here when it calls emit('name'), with the value as "event". */
    private function heard(string $tag, array $emits, Attribute $attribute, int $id): string
    {
        [$name, $value, $line] = [substr($attribute->name, 3), $attribute->value, $attribute->line];
        if (!isset($emits[$name])) {
            $this->fail($line, "<$tag> does not emit '$name'" . ($emits ? ': it emits ' . implode(', ', array_keys($emits)) : ': it emits nothing'));
        }
        if (!$value instanceof Expr) {
            $this->fail($line, "Write on:$name={…}, with what it does between the braces");
        }
        if ($this->types->has('event')) {
            $this->fail($line, "'event' is what <$tag> sends here: rename yours");
        }
        $statements = array_map($this->block->read(...), Parser::statements($value->code, $this->file, $value->line));
        foreach ($statements as $statement) {
            $this->types->event($statement, ['event' => $emits[$name]]);
        }
        if (isset($this->events["$id:$name"])) {
            $this->fail($line, "on:$name is written twice");
        }
        $this->handle("$id:$name", '$l_event = $__value; ' . ToPhp::statements($statements, $this->language));

        return '(l_event = null) => { ' . ToJs::statements($statements, $this->language) . '}';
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
        $statements = array_map($this->block->read(...), Parser::statements($value->code, $this->file, $value->line));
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
        $this->handle($key, ToPhp::statements($statements, $this->language));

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
        $target = $this->target($attribute);
        $kind = $this->types->value($target)->kind;
        if (!in_array($kind, ['text', 'number', 'any'], true)) {
            $this->fail($attribute->line, "bind:value needs a text or a number, not $kind");
        }
        $assign = $this->written($target, $attribute->line);
        $this->handle("$id:input", ($kind === 'number' ? '$l___value = is_numeric($__value) ? (float) $__value : null; ' : '$l___value = $__value; ')
            . ToPhp::statements([$assign], $this->language));
        $number = $kind === 'number' ? 'true' : 'false';
        $part = "['bind', $id, $number, () => {$this->toJs($target)}, (l___value) => { " . ToJs::statements([$assign], $this->language) . "}, $attribute->line]";

        $printed = self::OPS . "print({$this->toPhp($target)})";
        if ($tag === 'textarea') {
            return [$part, '', 'echo ' . self::LIVE . "::text({$this->toPhp($target)});"];
        }
        if ($tag === 'select') {
            $this->selects[$id] = $printed;
            $this->depths[$id] = count($this->blocks);

            return [$part, '', null];
        }

        return [$part, "echo \\" . Escape::class . "::attr('value', $printed);", null];
    }

    private function handle(string $key, string $code): void
    {
        $this->finds[$key] = implode('', $this->rows);
        $this->events[$key][] = $code;
    }

    /** @return array{string, string} the part, and the attribute PHP prints */
    private function check(Element $element, Attribute $attribute, int $id): array
    {
        $types = array_filter($element->attributes, fn ($a) => strtolower($a->name) === 'type' && $a->value === ['checkbox']);
        if (strtolower($element->tag) !== 'input' || !$types || !$attribute->value instanceof Expr) {
            $this->fail($attribute->line, 'Write bind:checked={name} on <input type="checkbox">');
        }
        foreach ($element->attributes as $other) {
            if (strtolower($other->name) === 'checked') {
                $this->fail($other->line, 'bind:checked ticks the box itself');
            }
        }
        $target = $this->target($attribute);
        $kind = $this->types->value($target)->kind;
        if (!in_array($kind, ['bool', 'any'], true)) {
            $this->fail($attribute->line, "bind:checked needs true or false, not $kind");
        }
        $assign = $this->written($target, $attribute->line);
        $this->handle("$id:change", '$l___value = $__value === \'1\'; ' . ToPhp::statements([$assign], $this->language));

        return [
            "['check', $id, () => {$this->toJs($target)}, (l___value) => { " . ToJs::statements([$assign], $this->language) . "}, $attribute->line]",
            "if ({$this->toPhp($target)} === true) { echo ' checked'; }",
        ];
    }

    /**
     * A checkbox that puts its value in a list and takes it out: bind:checked on "the list includes it".
     *
     * @return array{string, string} the part, and the attribute PHP prints
     */
    private function group(Element $element, Attribute $attribute, int $id): array
    {
        $types = array_filter($element->attributes, fn ($a) => strtolower($a->name) === 'type' && $a->value === ['checkbox']);
        if (strtolower($element->tag) !== 'input' || !$types || !$attribute->value instanceof Expr) {
            $this->fail($attribute->line, 'Write bind:group={list} on <input type="checkbox" value="…">');
        }
        $value = null;
        foreach ($element->attributes as $other) {
            $name = strtolower($other->name);
            if ($name === 'checked' || $name === 'bind:checked') {
                $this->fail($other->line, 'bind:group ticks the box itself');
            }
            $value = $name === 'value' ? $other : $value;
        }
        $parts = $value?->value instanceof Expr ? [$value->value] : ($value?->value ?? []);
        if ($parts === [] || (count($parts) > 1)) {
            $this->fail($attribute->line, 'A checkbox with bind:group needs value="…" or value={…}: what it puts in the list');
        }
        $target = $this->target($attribute);
        $shape = $this->types->value($target);
        $holds = $shape->item?->kind ?? 'any';
        if ($shape->kind !== 'any' && ($shape->kind !== 'list' || !in_array($holds, ['text', 'number', 'null', 'any'], true))) {
            $this->fail($attribute->line, "bind:group needs a list of texts or numbers, not $shape");
        }
        if ($parts[0] instanceof Expr) {
            $of = $this->parse($parts[0]);
        } else {
            $text = html_entity_decode($parts[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $of = new Node('literal', $holds === 'number' && is_numeric($text) && is_finite((float) $text) ? (float) $text : $text, line: $value->line);
        }
        $kind = $this->types->value($of)->kind;
        if (in_array($holds, ['text', 'number'], true) && !in_array($kind, [$holds, 'null', 'any'], true)) {
            $this->fail($value->line, "This checkbox puts in a $kind, and the list holds {$holds}s: write value={…}");
        }
        $call = static fn (string $name, Node $list) => new Node('call', $name, [$list, $of], $attribute->line);
        // Taken out first, so that it is never in the list twice.
        $ticked = new Node('cond', null, [new Node('name', '__value', line: $attribute->line), $call('addItem', $call('removeItem', $target)), $call('removeItem', $target)], $attribute->line);
        $assign = new Node('assign', '=', [$target, $ticked], $attribute->line);
        $this->types->event($assign, ['__value' => new Shape('bool')]);
        $this->handle("$id:change", '$l___value = $__value === \'1\'; ' . ToPhp::statements([$assign], $this->language));
        $has = $call('includes', $target);

        return [
            "['check', $id, () => {$this->toJs($has)}, (l___value) => { " . ToJs::statements([$assign], $this->language) . "}, $attribute->line]",
            "if ({$this->toPhp($has)} === true) { echo ' checked'; }",
        ];
    }

    /** What a bind: writes to. */
    private function target(Attribute $attribute): Node
    {
        $target = $this->parse($attribute->value);
        $field = $target->type === 'op' && $target->value === 'get' && $target->args[0]->type === 'name' && $target->args[1]->type === 'literal';
        if ($target->type !== 'name' && !$field) {
            $this->fail($attribute->line, "{$attribute->name} takes a state value, or a field of one such as item.qty");
        }

        return $target;
    }

    private function written(Node $target, int $line): Node
    {
        $assign = new Node('assign', '=', [$target, new Node('name', '__value', line: $line)], $line);
        $this->types->event($assign, ['__value' => new Shape('any')]);

        return $assign;
    }

    /** Which option of a bound <select> the first view shows. */
    private function selected(Element $option): string
    {
        foreach ($option->attributes as $attribute) {
            if ($attribute->name !== 'value' || $attribute->value === null) {
                continue;
            }
            // The select is set when the state changes, so its options must not change under it.
            $advice = "The <option>s of a bound <select> cannot follow '%s': use fixed ones, or loop over a fromServer list";
            // A row of a list that follows the state follows it too. What is read here is not printed once.
            [$this->byRow, $read] = [true, $this->read];
            $worked = array_filter(is_array($attribute->value) ? $attribute->value : [$attribute->value], fn ($p) => $p instanceof Expr);
            if ($worked) {
                // Only the blocks inside the select: one around it makes and removes it whole.
                $this->still('option', $option->line, $advice, $this->depths[array_key_last($this->selects)]);
            }
            foreach ($worked as $part) {
                if (($name = $this->moves($this->parse($part), 'option', $option->line)) !== null) {
                    $this->fail($option->line, sprintf($advice, $name));
                }
            }
            [$this->byRow, $this->read] = [false, $read];
            [$value, , $shape] = $this->passed($attribute);
            if (!in_array($shape->kind, ['text', 'number', 'null', 'any'], true)) {
                $this->fail($option->line, "An <option> needs a text or a number as its value, not $shape");
            }
            if ($attribute->value instanceof Expr) {
                $value = self::OPS . "print($value)";
            }

            return 'if (' . end($this->selects) . " === $value) { echo ' selected'; }";
        }
        $this->fail($option->line, 'An <option> of a bound <select> needs a fixed value="…"');
    }

    /** A branch is a row that is there or not; the marker says which one PHP printed. */
    private function if(IfBlock $block): array
    {
        $id = ++$this->next;
        $php = $js = '';
        $templates = $branches = $conditions = [];
        $otherwise = "echo '<!--i:$id:-1-->'; ";
        foreach ($block->branches as $i => [$code, $children, $line]) {
            $row = $this->one($children, $line, '{#if} in a live component holds one element: wrap what it shows in it');
            if ($code !== null) {
                $condition = $this->block->read(Parser::expression($code, $this->file, $line));
                if (!in_array($this->types->value($condition)->kind, ['bool', 'any'], true)) {
                    $this->fail($line, 'A condition must be true or false: compare, such as count > 0 or name != \'\'');
                }
                $conditions[] = $condition;
            }
            // A later branch shows only when those before it do not.
            $this->blocks[] = $conditions;
            [$inside, $parts] = $this->nodes($row);
            array_pop($this->blocks);
            $templates[] = $this->blank;
            $branches[] = '() => [' . implode(', ', $parts) . ']';
            $inside = "echo '<!--i:$id:$i-->'; $inside";
            if ($code === null) {
                $otherwise = $inside;
            } else {
                $php .= ($i ? 'elseif' : 'if') . " ({$this->toPhp($condition)}) { $inside } ";
                $js .= "{$this->toJs($condition)} ? $i : ";
            }
        }
        $last = end($block->branches)[0] === null ? count($block->branches) - 1 : -1;
        $this->blank = "<!--i:$id--><!--/i-->";
        $part = "['if', $id, () => $js$last, " . json_encode($templates, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . ', [' . implode(', ', $branches) . "], $block->line]";

        return [$php . "else { $otherwise } echo '<!--/i-->';", [$part]];
    }

    /** @return array{Element} the one element between the braces of a block */
    private function one(array $children, int $line, string $advice): array
    {
        $found = array_values(array_filter($children, fn ($n) => !$n instanceof Text || trim($n->text) !== ''));
        if (count($found) !== 1 || !$found[0] instanceof Element) {
            $this->fail($line, $advice);
        }
        // What these print may be several elements, or none, and a row is one.
        $tag = $found[0]->tag;
        if ($tag === 'slot' || (ctype_upper($tag[0]) && $tag !== 'Image' && $this->live($tag) === null && $this->map?->get($tag) !== null)) {
            $this->fail($found[0]->line, "Put an element around <$tag> here: <div><$tag /></div>");
        }

        return $found;
    }

    private function each(EachBlock $block): array
    {
        $rows = $this->one($block->children, $block->line, '{#each} in a live component repeats one element: wrap the rows in it');
        [$items, $name, $key] = [$block->items, $block->value, $block->key];
        $list = $this->block->read(Parser::expression($items, $this->file, $block->line));
        $shape = $this->types->value($list);
        if (!in_array($shape->kind, ['list', 'any'], true)) {
            $this->fail($block->line, "{#each} needs a list, not {$shape->kind}");
        }
        $item = $shape->item ?? new Shape('any');
        $this->types->enter($name, $item, $block->line);
        $outer = $this->items;
        $this->items[$name] = $list;
        try {
            $keyNode = $this->block->read(Parser::expression((string) $key, $this->file, $block->line));
            if (!in_array($this->types->value($keyNode)->kind, ['number', 'text', 'any', 'null'], true)) {
                $this->fail($block->line, "The brackets of {#each} need a number or a text that tells the rows apart, such as ($name.id)");
            }
            $id = ++$this->next;
            $around = $this->rows;
            $this->rows[] = "\$l_$name = " . self::OPS . "items({$this->toPhp($list)})[\$__rows[" . count($around) . ']] ?? null; ';
            $this->keys[] = "\$__k$id";
            $this->blocks[] = [$list, $keyNode];
            [$php, $parts] = $this->nodes($rows);
            array_pop($this->blocks);
            array_pop($this->keys);
            $template = $this->blank;
            $this->rows = $around;
        } finally {
            $this->types->leave();
            $this->items = $outer;
        }
        $this->blank = "<!--e:$id--><!--/e-->";
        $keys = "\$__keys$id";
        $php = "echo '<!--e:$id-->'; $keys = []; foreach (" . self::OPS . "items({$this->toPhp($list)}) as \$l_$name) { "
            . "\$__k$id = " . self::LIVE . "::key($keys, {$this->toPhp($keyNode)}); $php } echo '<!--/e-->';";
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

    /** @return list<int> the lines of each {#if} that keeps a heading or a long text out of the first view */
    public static function unseen(LiveBlock $block, array $nodes): array
    {
        $lines = [];
        foreach ($nodes as $node) {
            if ($node instanceof IfBlock) {
                [$code, $children, $line] = $node->branches[0];
                $not = str_starts_with($code, '!');
                $state = $block->state[ltrim($code, '! ')] ?? $block->shared[ltrim($code, '! ')] ?? null;
                // Only what is sure: one state value, or its opposite, that starts the other way.
                if ($state !== null && $state[0]->type === 'literal' && $state[0]->value === $not && self::matters($children)) {
                    $lines[] = $line;
                }
            }
            $inside = match (true) {
                $node instanceof IfBlock => array_merge(...array_column($node->branches, 1)),
                $node instanceof Element, $node instanceof EachBlock => $node->children,
                default => [],
            };
            array_push($lines, ...self::unseen($block, $inside));
        }

        return $lines;
    }

    private static function matters(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Element && (preg_match('/^h[1-6]$/i', $node->tag) || self::matters($node->children))) {
                return true;
            }
            if ($node instanceof Text && mb_strlen(trim($node->text)) > 100) {
                return true;
            }
        }

        return false;
    }

    public static function opsSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/live/ops.js');
    }

    public static function fetchSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/live/fetch.js');
    }

    public static function runtimeSource(): string
    {
        return file_get_contents(__DIR__ . '/../../resources/live/runtime.js');
    }

    /** A shape as the module checks a stored value against it. */
    private static function plain(Shape $shape): mixed
    {
        return match ($shape->kind) {
            'list' => [self::plain($shape->item)],
            'record' => (object) array_map(self::plain(...), $shape->fields),
            default => $shape->kind,
        };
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
