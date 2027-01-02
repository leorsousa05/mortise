<?php
namespace Mortise\Cli;

use Mortise\Build\Files;
use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\BlockSplitter;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Compiler\ServerBlock;
use Mortise\Diagnostic;
use Mortise\Http\App;
use Mortise\Live\Node;
use Mortise\Live\Parser;
use Mortise\Live\Shape;
use Mortise\Runtime\Component;
use Mortise\Runtime\Renderer;
use Mortise\Runtime\Saved;
use Mortise\Runtime\Spam;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * "mortise test": renders a live component, clicks and types as a visitor would, and looks at the
 * text that shows. No browser: the state is kept in PHP, which gives what the browser gives.
 */
final class TestRunner
{
    private const STEPS = 'Write visit "/path" or render <Name />, then click "…", type "…" into "…", reply "/file.json" with error (or a value), expect [no] text "…", expect at "/path", expect saved "name" with "…", expect mail to "a@b.c" with "…" or expect disabled "…" (or enabled)';
    private const BLOCKS = ['address', 'article', 'aside', 'br', 'button', 'dd', 'div', 'dl', 'dt', 'fieldset', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'label', 'li', 'main', 'nav', 'ol', 'option', 'p', 'section', 'summary', 'table', 'td', 'th', 'tr', 'ul'];

    /** @var list<Component> what the test rendered, side by side as on a page */
    private array $components = [];
    /** Holds the shared values of one test. */
    private ?Renderer $renderer = null;
    /** @var array<string, class-string> the compiled components */
    private array $classes = [];
    /** One for the whole run, so that a component and those inside it are compiled once. */
    private ?ComponentMap $map = null;
    /** @var array<string, string> the source of each component, by file */
    private array $sources = [];
    /** @var array<string, true> the files whose class exists */
    private array $defined = [];
    /** @var ?array<string, Component> while exploring: one of each, so that load() runs only once */
    private ?array $ready = null;
    private static int $loaded = 0;
    /** The pages, once a test has visited one. */
    private ?Visitor $visitor = null;
    /** Whether this test is on a page, not on a component. */
    private bool $visiting = false;

    public function __construct(private readonly string $root)
    {
        \Mortise\Runtime\Context::$root = $root;
    }

    /**
     * @param ?string $only a file under tests/, or null for all of them
     * @return list<Diagnostic> one for each test that failed
     */
    public function run(?string $only = null): array
    {
        App::classes("{$this->root}/src/app");
        $files = $only !== null ? [$only] : array_map(
            fn ($name) => "tests/$name",
            array_values(array_filter(array_keys(Files::all("{$this->root}/tests")), fn ($name) => str_ends_with($name, '.test'))),
        );
        $problems = [];
        try {
        foreach ($files as $file) {
            $source = @file_get_contents("{$this->root}/$file");
            if ($source === false) {
                $problems[] = $this->problem($file, 1, "$file cannot be read");
                continue;
            }
            $failed = false;
            foreach (preg_split('/\R/', $source) as $i => $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (preg_match('/^test "(.*)"$/', $line)) {
                    [$this->components, $this->renderer, $failed, $this->visiting] = [[], null, false, false];
                    $this->visitor?->reset();
                    continue;
                }
                // After its first failure a test has nothing more to say.
                if ($failed) {
                    continue;
                }
                // A warning is a failure, as it is for "mortise check".
                set_error_handler(self::asError(...));
                try {
                    $this->step($line);
                } catch (CompileError $e) {
                    array_push($problems, ...$e->diagnostics);
                    $failed = true;
                } catch (\Throwable $e) {
                    $problems[] = $this->problem($file, $i + 1, $e->getMessage());
                    $failed = true;
                } finally {
                    restore_error_handler();
                }
            }
        }

        } finally {
            $this->visitor?->close();
            $this->visitor = null;
        }

        // Every test that renders a component with an error finds the same one.
        return array_values(array_column(array_map(fn (Diagnostic $p) => ["$p->file:$p->line:$p->message", $p], $problems), 1, 0));
    }

    private static function asError(int $level, string $message): bool
    {
        return error_reporting() & $level ? throw new \ErrorException($message, 0, $level) : false;
    }

    private function problem(string $file, int $line, string $message): Diagnostic
    {
        return new Diagnostic(Code::TestFailed->value, $file, $line, $message, Code::TestFailed->fix() . ": vendor/bin/mortise test $file");
    }

    private function step(string $line): void
    {
        if (preg_match('/^visit "(.*)"$/', $line, $m)) {
            $this->visit($m[1]);
        } elseif (preg_match('/^expect at "(.*)"$/', $line, $m)) {
            if (($at = $this->visitor?->path) !== $m[1] || !$this->visiting) {
                throw new \RuntimeException($this->visiting ? "The page is \"$at\"" : 'Start the test with visit "/path"');
            }
        } elseif (preg_match('/^expect saved "(.*?)" with "(.*)"$/', $line, $m)) {
            $this->expectSaved($m[1], $m[2]);
        } elseif (preg_match('/^expect mail to "(.*?)" with "(.*)"$/', $line, $m)) {
            $this->expectSaved('outbox', $m[2], $m[1]);
        } elseif (preg_match('~^render <([A-Z]\w*)(.*?)/?>$~', $line, $m)) {
            $this->visiting = false;
            $this->render($m[1], $m[2]);
        } elseif (preg_match('/^click "(.*)"$/', $line, $m)) {
            $this->click($m[1]);
        } elseif (preg_match('/^reply "([^"]*)" with (.+)$/', $line, $m)) {
            $this->reply($m[1], $m[2]);
        } elseif (preg_match('/^type "(.*)" into "(.*)"$/', $line, $m)) {
            $this->type($m[1], $m[2]);
        } elseif (preg_match('/^expect (disabled|enabled) "(.*)"$/', $line, $m)) {
            $is = self::disabled($this->clickable($m[2])) ? 'disabled' : 'enabled';
            if ($is !== $m[1]) {
                throw new \RuntimeException("\"{$m[2]}\" is $is");
            }
        } elseif (preg_match('/^expect (no )?text "(.*)"$/', $line, $m)) {
            $shown = self::text($this->page());
            if (str_contains($shown, $m[2]) === ($m[1] !== '')) {
                throw new \RuntimeException(($m[1] === '' ? "No text \"{$m[2]}\"" : "Text \"{$m[2]}\" is there") . ". The page shows: $shown");
            }
        } else {
            throw new \RuntimeException(self::STEPS);
        }
    }

    /** @param ?string $to only messages of mail() to this address */
    private function expectSaved(string $name, string $value, ?string $to = null): void
    {
        if (!$this->visiting) {
            throw new \RuntimeException('Start the test with visit "/path"');
        }
        $lines = Saved::lines(Saved::file($name));
        if ($to !== null) {
            $lines = array_values(array_filter($lines, fn ($line) => ($line['to'] ?? null) === $to));
        }
        foreach ($lines as $line) {
            $found = false;
            array_walk_recursive($line, function (mixed $one) use (&$found, $value): void {
                $found = $found || str_contains((string) $one, $value);
            });
            if ($found) {
                return;
            }
        }
        if ($to !== null) {
            throw new \RuntimeException($lines ? "No mail to $to has \"$value\"" : "No mail was sent to $to");
        }
        throw new \RuntimeException($lines ? "No line saved in \"$name\" has \"$value\"" : "Nothing was saved in \"$name\"");
    }

    private function visit(string $path): void
    {
        if (!$this->visitor) {
            $visitor = new Visitor($this->root);
            if ($problems = $visitor->compile()) {
                $visitor->close();
                throw CompileError::all($problems);
            }
            $this->visitor = $visitor;
            $visitor->reset();
        }
        $this->visiting = true;
        $this->visitor->open($path);
    }

    /** What the browser would fetch: every request for this address gets the reply. */
    private function reply(string $address, string $with): void
    {
        $value = $with === 'error' ? null : self::constant(Parser::expression($with, 'tests', 1));
        $waiting = $this->waiting();
        if (!isset($waiting[$address])) {
            throw new \RuntimeException("Nothing is waiting for \"$address\". Waiting: " . ($waiting ? '"' . implode('", "', array_keys($waiting)) . '"' : 'nothing'));
        }
        foreach ($waiting[$address] as [$component, $name]) {
            $shape = $component->__fetches[$name][4];
            if (($why = $shape->wrong($value, $name)) !== null) {
                throw new \RuntimeException("The reply does not fit: $why");
            }
            $component->__fetches[$name] = [$address, $with === 'error' ? null : $shape->pick($value), false, $with === 'error', $shape];
        }
    }

    /** @return array<string, list<array{object, string}>> the components and names waiting for each address */
    private function waiting(): array
    {
        $this->page();
        $waiting = [];
        $look = function (object $component) use (&$look, &$waiting): void {
            foreach ($component->__fetches as $name => [$address, , $loading]) {
                if ($loading) {
                    $waiting[$address][] = [$component, $name];
                }
            }
            array_map($look, $component->__children);
        };
        array_map($look, $this->components);

        return $waiting;
    }

    private function render(string $name, string $attributes): void
    {
        $props = [];
        preg_match_all('/\s*(\w+)(?:=(?:"([^"]*)"|\{((?:[^{}]|\{(?3)\})*)\}))?/', $attributes, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($all as $one) {
            $props[$one[1]] = $one[2] ?? (isset($one[3]) ? self::constant(Parser::expression($one[3], 'tests', 1)) : true);
        }

        $this->renderer ??= new Renderer(null);
        if (isset($this->ready["$name $attributes"])) {
            $component = clone $this->ready["$name $attributes"];
            $component->__attach($this->renderer, []);
            $this->components[] = $component;

            return;
        }
        $class = $this->classes[$name] ??= $this->compiled($name);
        $component = new $class($props);
        $component->__attach($this->renderer, []);
        if (method_exists($component, 'load')) {
            $component->load();
        }
        $this->components[] = $component;
        if ($this->ready !== null) {
            // Rendered first, so that those inside are made, and load(), only once.
            $this->page();
            $this->ready["$name $attributes"] = clone $component;
        }
    }

    private function sources(string $prefix = 'Mortise_'): array
    {
        $map = new ComponentMap($prefix);
        $sources = [];
        foreach (Files::all("{$this->root}/src/components") as $path => $full) {
            if (str_ends_with($path, '.mor')) {
                $source = file_get_contents($full);
                $map->add(basename($path, '.mor'), "src/components/$path", $source);
                $sources["src/components/$path"] = $source;
            }
        }

        return [$map, $sources];
    }

    private function compiled(string $name): string
    {
        if ($this->map === null) {
            [$this->map, $this->sources] = $this->sources('MortiseTest' . ++self::$loaded . '_');
            // Plain components inside are compiled when a render first asks for them.
            $files = array_column($this->map->all(), 'file', 'class');
            spl_autoload_register(function (string $class) use ($files): void {
                if (isset($files[$class])) {
                    $this->define($this->compiler(), $files[$class]);
                }
            });
        }
        $found = $this->map->get($name) ?? throw new \RuntimeException("There is no component <$name>");
        $compiler = $this->compiler();
        if (!str_contains($this->define($compiler, $found['file']), 'function __event(')) {
            throw new \RuntimeException("<$name> has no <Live> block: tests drive live components");
        }
        // Then every live component inside it, at any depth.
        foreach (array_keys($this->map->live) as $file) {
            $this->define($compiler, $file);
        }

        return $found['class'];
    }

    /** @return string the code of the class, when it was just made */
    private function compiler(): Compiler
    {
        $config = "{$this->root}/config/site.php";

        return new Compiler($this->map, (is_file($config) ? (require $config)['language'] ?? null : null) ?: 'en');
    }

    private function define(Compiler $compiler, string $file): string
    {
        $code = $compiler->compile($this->sources[$file], $file, $this->map->className(basename($file, '.mor')));
        if (!isset($this->defined[$file])) {
            $path = tempnam(sys_get_temp_dir(), 'mortise');
            file_put_contents($path, $code);
            require $path;
            unlink($path);
            $this->defined[$file] = true;
        }

        return $code;
    }

    /**
     * Clicks and types at random in every live component, with the same steps every time.
     * @return list<Diagnostic> one for each component that broke, with the fewest steps that still break it
     */
    public function explore(int $runs = 5, int $length = 30): array
    {
        App::classes("{$this->root}/src/app");
        $this->ready = [];
        $problems = [];
        foreach ($this->sources()[1] as $file => $source) {
            $blocks = BlockSplitter::split($source, $file);
            if ($blocks->live === null) {
                continue;
            }
            $name = basename($file, '.mor');
            $render = "render <$name";
            // Only a prop can be given, not a state of <Server>; one with no default must be.
            $shapes = Parser::block($blocks->live, $file, $blocks->liveLine)->fromServer;
            foreach (ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file)->props as $prop) {
                $value = isset($shapes[$prop->name]) ? self::sample($shapes[$prop->name]) : ($prop->default !== null ? null : match (ltrim($prop->type, '?')) {
                    'int', 'float' => '1',
                    'bool' => 'true',
                    'array' => '[]',
                    default => "'item 1'",
                });
                $render .= $value === null ? '' : " {$prop->name}={{$value}}";
            }
            $render .= ' />';
            for ($seed = 1; $seed <= $runs; $seed++) {
                $random = new Randomizer(new Mt19937($seed));
                $steps = [$render];
                $wrong = $this->replay($steps);
                if ($this->components === [] || $wrong !== null) {
                    break; // Made-up values cannot render it: nothing is known about using it.
                }
                for ($i = 0; $wrong === null && $i < $length; $i++) {
                    if (($step = $this->anyStep($random)) === null) {
                        break;
                    }
                    $steps[] = $step;
                    // On the state so far, not from the start again.
                    $wrong = $this->replay([$step], false);
                }
                if ($wrong === null) {
                    continue;
                }
                for ($i = count($steps) - 1; $i > 0; $i--) {
                    $fewer = $steps;
                    array_splice($fewer, $i, 1);
                    if ($this->replay($fewer) === $wrong) {
                        $steps = $fewer;
                    }
                }
                $test = "test \"$name\"\n  " . implode("\n  ", $steps) . "\n  expect no text \"(replayed)\"\n";
                $problems[] = new Diagnostic(Code::BrokenByUse->value, $file, $blocks->liveLine, "Using <$name> breaks it: $wrong", Code::BrokenByUse->fix() . ":\n$test");
                break;
            }
        }

        return $problems;
    }

    /** What goes wrong in these steps, or null. A step the page cannot take is not a break. */
    private function replay(array $steps, bool $fresh = true): ?string
    {
        if ($fresh) {
            [$this->components, $this->renderer] = [[], null];
        }
        set_error_handler(self::asError(...));
        try {
            foreach ($steps as $step) {
                $this->step($step);
            }
            $this->page();
        } catch (\RuntimeException | CompileError) {
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        } finally {
            restore_error_handler();
        }

        return null;
    }

    private function anyStep(Randomizer $random): ?string
    {
        $elements = self::visible($this->page());
        $steps = [];
        foreach ($elements as $element) {
            $type = $element['attributes']['type'] ?? '';
            if (in_array($element['tag'], ['button', 'a'], true) || ($element['tag'] === 'input' && in_array($type, ['button', 'submit'], true))) {
                $name = $element['attributes']['aria-label'] ?? ($element['tag'] === 'input' ? $element['attributes']['value'] ?? '' : self::text($element));
                $steps[] = "click \"$name\"";
            }
        }
        foreach (self::fields($elements, '') as [$name, $element]) {
            if (in_array($element['attributes']['type'] ?? '', ['checkbox', 'radio'], true)) {
                $steps[] = "click \"$name\"";
                continue;
            }
            $values = ['', 'a', 'É', '0', '-1', '2.5', '1e9', '<b>'];
            if ($element['tag'] === 'select') {
                $values = array_map(self::text(...), array_values(array_filter(self::visible($element), fn ($o) => $o['tag'] === 'option')));
            }
            if ($values) {
                $steps[] = 'type "' . $values[$random->getInt(0, count($values) - 1)] . "\" into \"$name\"";
            }
        }

        foreach ($this->waiting() as $address => [[$component, $name]]) {
            $shape = $component->__fetches[$name][4];
            $steps[] = "reply \"$address\" with error";
            $steps[] = "reply \"$address\" with " . self::sample($shape);
            if ($shape->kind === 'list') {
                $steps[] = "reply \"$address\" with []";
            }
        }

        return $steps ? $steps[$random->getInt(0, count($steps) - 1)] : null;
    }

    /** A value of this shape, as a test writes it. */
    private static function sample(Shape $shape, int $row = 1): string
    {
        return match ($shape->kind) {
            'number' => (string) $row,
            'text' => "'item $row'",
            'bool' => $row === 1 ? 'true' : 'false',
            'list' => '[' . self::sample($shape->item ?? new Shape('any'), 1) . ', ' . self::sample($shape->item ?? new Shape('any'), 2) . ']',
            'record' => '{' . implode(', ', array_map(fn ($name, $field) => "$name: " . self::sample($field, $row), array_keys($shape->fields), $shape->fields)) . '}',
            default => 'null',
        };
    }

    /** A value written in a test: no names, so nothing is evaluated. */
    private static function constant(Node $node): mixed
    {
        return match (true) {
            $node->type === 'literal' => is_float($node->value) && floor($node->value) === $node->value && abs($node->value) < 1e15 ? (int) $node->value : $node->value,
            $node->type === 'list' => array_map(self::constant(...), $node->args),
            $node->type === 'record' => array_combine($node->value, array_map(self::constant(...), $node->args)),
            $node->type === 'op' && $node->value === 'neg' => -self::constant($node->args[0]),
            default => throw new \RuntimeException('A prop in a test is a fixed value'),
        };
    }

    private function page(): array
    {
        if ($this->visiting) {
            // Only what shows: not the head, nor the code of a script.
            return self::tree(preg_replace('~<!doctype[^>]*>|<(head|script|style|template)\b[^>]*>.*?</\1\s*>~is', '', $this->visitor->html), null);
        }
        if ($this->components === []) {
            throw new \RuntimeException('Start the test with render <Name />');
        }
        $page = null;
        foreach ($this->components as $component) {
            ob_start();
            try {
                $component->__render();
            } finally {
                $html = ob_get_clean();
            }
            $tree = self::tree($html, $component);
            if ($page === null) {
                $page = $tree;
            } else {
                array_push($page['children'], ...$tree['children']);
            }
        }

        return $page;
    }

    /**
     * Reads the HTML that the compiler writes: quoted and escaped attributes, every element closed.
     * Each element gets the component that printed it and the rows of its live lists it is in,
     * which is what an event needs to know. "from" says where a component inside another sits.
     */
    private static function tree(string $html, ?Component $component): array
    {
        $root = ['tag' => '', 'attributes' => [], 'children' => [], 'rows' => [], 'component' => $component, 'from' => null];
        // How many components inside each one were met: they are printed in the order kept.
        $met = [];
        $open = [&$root];
        // Per depth: which {#each} is open here, and how many rows it has had.
        $lists = [];
        // How deep the tree was at each <!--s-->: what PHP printed once holds no marks of this component.
        $still = [];
        preg_match_all('~<!--(.*?)-->|</([\w:-]+)>|<([\w:-]+)((?:\s+[^\s=/>]+(?:="[^"]*")?)*)\s*/?>|([^<]+)~s', $html, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($tokens as $token) {
            $depth = count($open) - 1;
            if (isset($token[1])) {
                if ($component === null) {
                    continue;
                }
                if ($token[1] === 's') {
                    $still[] = count($open);
                } elseif ($token[1] === '/s') {
                    // {@html} may leave an element open.
                    array_splice($open, array_pop($still) ?? count($open));
                } elseif ($still) {
                    continue;
                } elseif (str_starts_with($token[1], 'e:')) {
                    $lists[$depth][] = 0;
                } elseif ($token[1] === '/e') {
                    array_pop($lists[$depth]);
                }
            } elseif (isset($token[2])) {
                if (count($open) > (end($still) ?: 1)) {
                    array_pop($open);
                }
            } elseif (isset($token[3])) {
                preg_match_all('/([^\s=]+)(?:="([^"]*)")?/', $token[4] ?? '', $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
                $attributes = [];
                foreach ($found as $one) {
                    $attributes[$one[1]] = html_entity_decode($one[2] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $rows = $open[$depth]['rows'];
                if (!empty($lists[$depth])) {
                    $last = array_key_last($lists[$depth]);
                    $rows[] = $lists[$depth][$last]++;
                }
                [$owner, $from] = [$open[$depth]['component'], $open[$depth]['from']];
                if ($still) {
                    unset($attributes['data-m'], $attributes['data-live']);
                }
                if ($component !== null && isset($attributes['data-live'])) {
                    $at = $met[spl_object_id($owner)] ?? 0;
                    $met[spl_object_id($owner)] = $at + 1;
                    $from = [$owner, $attributes['data-live'], $rows, $from];
                    // Its own marks and rows start over.
                    [$owner, $rows] = [array_values($owner->__children)[$at], []];
                }
                $element = ['tag' => strtolower($token[3]), 'attributes' => $attributes, 'children' => [], 'rows' => $rows, 'component' => $owner, 'from' => $from];
                $at = array_push($open[$depth]['children'], $element) - 1;
                if (!str_ends_with($token[0], '/>') && !in_array($element['tag'], \Mortise\Compiler\MarkupParser::VOID, true)) {
                    $open[] = &$open[$depth]['children'][$at];
                }
            } elseif (isset($token[5])) {
                $open[$depth]['children'][] = html_entity_decode($token[5], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $root;
    }

    /** What a visitor reads: nothing hidden, one space where the markup or a block gives one. */
    private static function text(array $element): string
    {
        $walk = function (array $element) use (&$walk): string {
            if (isset($element['attributes']['hidden']) || in_array($element['tag'], ['script', 'style', 'template'], true)) {
                return '';
            }
            $text = '';
            foreach ($element['children'] as $child) {
                $text .= is_string($child) ? $child : $walk($child);
            }

            return in_array($element['tag'], self::BLOCKS, true) ? " $text " : $text;
        };

        return trim(preg_replace('/\s+/u', ' ', $walk($element)));
    }

    /** @return list<array> the visible elements, each with its ancestors under "above" */
    private static function visible(array $element, array $above = []): array
    {
        if (isset($element['attributes']['hidden'])) {
            return [];
        }
        $found = [$element + ['above' => $above]];
        foreach ($element['children'] as $child) {
            if (!is_string($child)) {
                array_push($found, ...self::visible($child, [...$above, $element]));
            }
        }

        return $found;
    }

    /** @return list<array{string, array}> the visible fields, each with what a visitor calls it */
    private static function fields(array $elements, string $label): array
    {
        $ids = [];
        foreach ($elements as $element) {
            if ($element['tag'] === 'label' && isset($element['attributes']['for']) && self::text($element) === $label) {
                $ids[] = $element['attributes']['for'];
            }
        }
        $fields = [];
        foreach ($elements as $element) {
            if (!in_array($element['tag'], ['input', 'textarea', 'select'], true)) {
                continue;
            }
            $attributes = $element['attributes'];
            // The trap of Mortise is not a field a visitor sees.
            if (($attributes['name'] ?? null) === Spam::FIELD) {
                continue;
            }
            $name = $attributes['aria-label'] ?? null;
            foreach ($element['above'] as $parent) {
                // The text of the label, without the field's own content.
                $name ??= $parent['tag'] === 'label' ? self::text(['children' => array_filter($parent['children'], fn ($c) => is_string($c) || !in_array($c['tag'], ['input', 'textarea', 'select'], true)), 'tag' => '', 'attributes' => []]) : null;
            }
            $name ??= in_array($attributes['id'] ?? null, $ids, true) ? $label : ($attributes['placeholder'] ?? '');
            $fields[] = [$name, $element];
        }

        return $fields;
    }

    /** Itself, or a <fieldset> around it. */
    private static function disabled(array $element): bool
    {
        return isset($element['attributes']['disabled'])
            || array_filter($element['above'], fn ($one) => $one['tag'] === 'fieldset' && isset($one['attributes']['disabled'])) !== [];
    }

    /** The one button, link, checkbox or radio with these words. */
    private function clickable(string $words): array
    {
        $buttons = [];
        $elements = self::visible($this->page());
        foreach (self::fields($elements, $words) as [$name, $element]) {
            if (in_array($element['attributes']['type'] ?? '', ['checkbox', 'radio'], true)) {
                $buttons[] = [$name, $element];
            }
        }
        foreach ($elements as $element) {
            $type = $element['attributes']['type'] ?? '';
            if (in_array($element['tag'], ['button', 'a'], true) || ($element['tag'] === 'input' && in_array($type, ['button', 'submit'], true))) {
                $name = $element['attributes']['aria-label'] ?? ($element['tag'] === 'input' ? $element['attributes']['value'] ?? '' : self::text($element));
                $buttons[] = [$name, $element];
            }
        }
        $matches = array_values(array_filter($buttons, fn ($button) => $button[0] === $words));
        if (count($matches) !== 1) {
            $all = $buttons ? '"' . implode('", "', array_column($buttons, 0)) . '"' : 'none';
            throw new \RuntimeException((count($matches) ? count($matches) . " buttons or links say \"$words\": give each an aria-label" : "Nothing to click says \"$words\"") . ". There are: $all");
        }

        return $matches[0][1];
    }

    private function click(string $words): void
    {
        $element = $this->clickable($words);
        if (self::disabled($element)) {
            throw new \RuntimeException("\"$words\" is disabled");
        }
        if ($this->visiting) {
            $this->visitor->click($element, $words);

            return;
        }
        $type = $element['attributes']['type'] ?? '';
        $box = $type === 'checkbox' || $type === 'radio';
        $checked = isset($element['attributes']['checked']);
        $value = $box ? ($type === 'checkbox' && $checked ? '' : '1') : null;
        [$handled, $prevented] = $this->dispatch($element, 'click', $value);
        if ($box) {
            // A radio that is picked already changes nothing.
            foreach ($type === 'radio' && $checked ? [] : ['input', 'change'] as $event) {
                $handled = $this->dispatch($element, $event, $value)[0] || $handled;
            }
        } elseif (!$prevented && $element['tag'] !== 'a' && ($element['attributes']['type'] ?? 'submit') === 'submit') {
            // A button in a form also sends it, unless its click says .prevent.
            foreach (array_reverse($element['above']) as $parent) {
                if ($parent['tag'] === 'form') {
                    // With method="post" it goes to submit() of the page, which "mortise render --post" runs.
                    $handled = $this->dispatch($parent, 'submit')[0] || $handled || strtolower($parent['attributes']['method'] ?? '') === 'post';
                    break;
                }
            }
        }
        if (!$handled) {
            throw new \RuntimeException("Nothing happens on \"$words\": it has no on:click");
        }
    }

    private function type(string $value, string $label): void
    {
        $fields = self::fields(self::visible($this->page()), $label);
        $names = array_column($fields, 0);
        $matches = array_column(array_filter($fields, fn ($field) => $field[0] === $label), 1);
        if (count($matches) !== 1) {
            throw new \RuntimeException((count($matches) ? "Several fields are called \"$label\"" : "No field is called \"$label\"") . '. There are: ' . ($names ? '"' . implode('", "', $names) . '"' : 'none'));
        }
        $field = $matches[0];
        if (self::disabled($field) || isset($field['attributes']['readonly'])) {
            throw new \RuntimeException("\"$label\" is disabled or read-only");
        }
        if ($field['tag'] === 'select') {
            $options = [];
            foreach (self::visible($field) as $option) {
                if ($option['tag'] === 'option') {
                    $options[self::text($option)] = $option['attributes']['value'] ?? self::text($option);
                }
            }
            $value = $options[$value] ?? (in_array($value, $options, true) ? $value
                : throw new \RuntimeException("\"$label\" has no option \"$value\". There are: \"" . implode('", "', array_keys($options)) . '"'));
        }
        if ($this->visiting) {
            $this->visitor->type($field, $value);

            return;
        }
        $input = $this->dispatch($field, 'input', $value)[0];
        if (!$this->dispatch($field, 'change', $value)[0] && !$input) {
            throw new \RuntimeException("\"$label\" has no bind:value, on:input or on:change");
        }
    }

    /**
     * The element and then each one around it, as an event bubbles.
     * @return array{bool, bool} whether anything ran, and whether it said .prevent
     */
    private function dispatch(array $element, string $name, ?string $value = null): array
    {
        $handled = $prevented = false;
        foreach ([$element, ...array_reverse($element['above'] ?? [])] as $one) {
            $id = $one['attributes']['data-m'] ?? null;
            if ($id !== null && $one['component']->__event("$id:$name", $one['rows'], $value)) {
                $handled = true;
                $prevented = $prevented || in_array("$id:$name", $one['component']::PREVENTS, true);
                // Those inside take the new values before anything else happens.
                $this->page();
                $this->tell($one['component'], $one['from']);
            }
        }

        return [$handled, $prevented];
    }

    /** Runs what the component above does for each emit(), and so on up. */
    private function tell(Component $component, ?array $from): void
    {
        $told = $component->__told;
        $component->__told = [];
        foreach ($from === null ? [] : $told as [$name, $value]) {
            [$holder, $id, $rows, $up] = $from;
            // shortcut: the row is found by its place in the list, so a second emit after the first removed rows reaches the next one; find rows by key if that happens.
            if ($holder->__event("$id:$name", $rows, $value)) {
                $this->page();
                $this->tell($holder, $up);
            }
        }
    }
}
