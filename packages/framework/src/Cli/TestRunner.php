<?php
namespace Mortise\Cli;

use Mortise\Build\Files;
use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Diagnostic;
use Mortise\Http\App;
use Mortise\Live\Node;
use Mortise\Live\Parser;
use Mortise\Runtime\Component;

/**
 * "mortise test": renders a live component, clicks and types as a visitor would, and looks at the
 * text that shows. No browser: the state is kept in PHP, which gives what the browser gives.
 */
final class TestRunner
{
    private const STEPS = 'Write render <Name />, click "…", type "…" into "…", expect text "…" or expect no text "…"';
    private const BLOCKS = ['address', 'article', 'aside', 'br', 'button', 'dd', 'div', 'dl', 'dt', 'fieldset', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'label', 'li', 'main', 'nav', 'ol', 'option', 'p', 'section', 'summary', 'table', 'td', 'th', 'tr', 'ul'];

    private ?Component $component = null;
    private static int $loaded = 0;

    public function __construct(private readonly string $root) {}

    /**
     * @param ?string $only a file under tests/, or null for all of them
     * @return list<Diagnostic> one for each test that failed
     */
    public function run(?string $only = null): array
    {
        App::classes("{$this->root}/app");
        $files = $only !== null ? [$only] : array_map(
            fn ($name) => "tests/$name",
            array_values(array_filter(array_keys(Files::all("{$this->root}/tests")), fn ($name) => str_ends_with($name, '.test'))),
        );
        $problems = [];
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
                    [$this->component, $failed] = [null, false];
                    continue;
                }
                // After its first failure a test has nothing more to say.
                if ($failed) {
                    continue;
                }
                try {
                    $this->step($line);
                } catch (CompileError $e) {
                    array_push($problems, ...$e->diagnostics);
                    $failed = true;
                } catch (\Throwable $e) {
                    $problems[] = $this->problem($file, $i + 1, $e->getMessage());
                    $failed = true;
                }
            }
        }

        return $problems;
    }

    private function problem(string $file, int $line, string $message): Diagnostic
    {
        return new Diagnostic(Code::TestFailed->value, $file, $line, $message, Code::TestFailed->fix() . ": vendor/bin/mortise test $file");
    }

    private function step(string $line): void
    {
        if (preg_match('~^render <([A-Z]\w*)(.*?)/?>$~', $line, $m)) {
            $this->render($m[1], $m[2]);
        } elseif (preg_match('/^click "(.*)"$/', $line, $m)) {
            $this->click($m[1]);
        } elseif (preg_match('/^type "(.*)" into "(.*)"$/', $line, $m)) {
            $this->type($m[1], $m[2]);
        } elseif (preg_match('/^expect (no )?text "(.*)"$/', $line, $m)) {
            $shown = self::text($this->page());
            if (str_contains($shown, $m[2]) === ($m[1] !== '')) {
                throw new \RuntimeException(($m[1] === '' ? "No text \"{$m[2]}\"" : "Text \"{$m[2]}\" is there") . ". The page shows: $shown");
            }
        } else {
            throw new \RuntimeException(self::STEPS);
        }
    }

    private function render(string $name, string $attributes): void
    {
        $map = new ComponentMap();
        $sources = [];
        foreach (Files::all("{$this->root}/components") as $path => $full) {
            if (str_ends_with($path, '.mor')) {
                $source = file_get_contents($full);
                $map->add(basename($path, '.mor'), "components/$path", $source);
                $sources["components/$path"] = $source;
            }
        }
        $found = $map->get($name) ?? throw new \RuntimeException("There is no component <$name>");

        $props = [];
        preg_match_all('/\s*(\w+)(?:=(?:"([^"]*)"|\{((?:[^{}]|\{(?3)\})*)\}))?/', $attributes, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($all as $one) {
            $props[$one[1]] = $one[2] ?? (isset($one[3]) ? self::constant(Parser::expression($one[3], 'tests', 1)) : true);
        }

        $class = 'MortiseTest' . ++self::$loaded;
        $config = "{$this->root}/config/site.php";
        $language = (is_file($config) ? (require $config)['language'] ?? null : null) ?: 'en';
        $code = (new Compiler($map, $language))->compile($sources[$found['file']], $found['file'], $class);
        if (!str_contains($code, 'function __event(')) {
            throw new \RuntimeException("<$name> has no <Live> block: tests drive live components");
        }
        $path = tempnam(sys_get_temp_dir(), 'mortise');
        file_put_contents($path, $code);
        require $path;
        unlink($path);

        $this->component = new $class($props);
        if (method_exists($this->component, 'load')) {
            $this->component->load();
        }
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
        if ($this->component === null) {
            throw new \RuntimeException('Start the test with render <Name />');
        }
        ob_start();
        try {
            $this->component->__render();
        } finally {
            $html = ob_get_clean();
        }

        return self::tree($html);
    }

    /**
     * Reads the HTML that the compiler writes: quoted and escaped attributes, every element closed.
     * Each element of a live list gets the rows it is in, which is what an event needs to know.
     */
    private static function tree(string $html): array
    {
        $root = ['tag' => '', 'attributes' => [], 'children' => [], 'rows' => []];
        $open = [&$root];
        // Per depth: which {#each} is open here, and how many rows it has had.
        $lists = [];
        preg_match_all('~<!--(.*?)-->|</([\w:-]+)>|<([\w:-]+)((?:\s+[^\s=/>]+(?:="[^"]*")?)*)\s*/?>|([^<]+)~s', $html, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($tokens as $token) {
            $depth = count($open) - 1;
            if (isset($token[1])) {
                if (str_starts_with($token[1], 'e:')) {
                    $lists[$depth][] = 0;
                } elseif ($token[1] === '/e') {
                    array_pop($lists[$depth]);
                }
            } elseif (isset($token[2])) {
                array_pop($open);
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
                $element = ['tag' => strtolower($token[3]), 'attributes' => $attributes, 'children' => [], 'rows' => $rows];
                $at = array_push($open[$depth]['children'], $element) - 1;
                if (!in_array($element['tag'], \Mortise\Compiler\MarkupParser::VOID, true)) {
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

    private function click(string $words): void
    {
        $buttons = [];
        foreach (self::visible($this->page()) as $element) {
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
        $element = $matches[0][1];
        if (isset($element['attributes']['disabled'])) {
            throw new \RuntimeException("\"$words\" is disabled");
        }
        [$handled, $prevented] = $this->dispatch($element, 'click');
        // A button in a form also sends it, unless its click says .prevent.
        if (!$prevented && $element['tag'] !== 'a' && ($element['attributes']['type'] ?? 'submit') === 'submit') {
            foreach (array_reverse($element['above']) as $parent) {
                if ($parent['tag'] === 'form') {
                    $handled = $this->dispatch($parent, 'submit')[0] || $handled;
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
        $elements = self::visible($this->page());
        $ids = [];
        foreach ($elements as $element) {
            if ($element['tag'] === 'label' && isset($element['attributes']['for']) && self::text($element) === $label) {
                $ids[] = $element['attributes']['for'];
            }
        }
        $names = [];
        $matches = [];
        foreach ($elements as $element) {
            if (!in_array($element['tag'], ['input', 'textarea', 'select'], true)) {
                continue;
            }
            $attributes = $element['attributes'];
            $name = $attributes['aria-label'] ?? null;
            foreach ($element['above'] as $parent) {
                // The text of the label, without the field's own content.
                $name ??= $parent['tag'] === 'label' ? self::text(['children' => array_filter($parent['children'], fn ($c) => is_string($c) || !in_array($c['tag'], ['input', 'textarea', 'select'], true)), 'tag' => '', 'attributes' => []]) : null;
            }
            $name ??= in_array($attributes['id'] ?? null, $ids, true) ? $label : ($attributes['placeholder'] ?? '');
            $names[] = $name;
            if ($name === $label) {
                $matches[] = $element;
            }
        }
        if (count($matches) !== 1) {
            throw new \RuntimeException((count($matches) ? "Several fields are called \"$label\"" : "No field is called \"$label\"") . '. There are: ' . ($names ? '"' . implode('", "', $names) . '"' : 'none'));
        }
        $field = $matches[0];
        if (isset($field['attributes']['disabled']) || isset($field['attributes']['readonly'])) {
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
            if ($id !== null && $this->component->__event("$id:$name", $one['rows'], $value)) {
                $handled = true;
                $prevented = $prevented || in_array("$id:$name", $this->component::PREVENTS, true);
            }
        }

        return [$handled, $prevented];
    }
}
