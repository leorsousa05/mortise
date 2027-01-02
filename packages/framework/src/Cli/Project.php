<?php
namespace Mortise\Cli;

use Mortise\Build\Files;
use Mortise\Code;
use Mortise\CompileError;
use Mortise\Compiler\BlockSplitter;
use Mortise\Compiler\ComponentMap;
use Mortise\Compiler\ServerBlock;
use Mortise\Diagnostic;
use Mortise\Http\Router;
use Mortise\Live\Parser as LiveParser;

/** The commands that read or add files in a project. */
final class Project
{
    public function __construct(private readonly string $root)
    {
        \Mortise\Runtime\Context::$root = $root;
    }

    /** @return list<array{name: string, file: string, props: list<array>, slots: list<string>, island: bool}> */
    public function components(): array
    {
        $map = new ComponentMap();
        foreach (Files::all("{$this->root}/src/components") as $name => $path) {
            if (str_ends_with($name, '.mor')) {
                $map->add(basename($name, '.mor'), "src/components/$name", file_get_contents($path));
            }
        }

        return array_map(static fn (array $component) => [
            'name' => $component['name'],
            'file' => $component['file'],
            'props' => array_values(array_map(static fn ($prop) => [
                'name' => $prop->name, 'type' => $prop->type, 'required' => $prop->default === null, 'default' => $prop->default,
            ], $component['props'])),
            'slots' => array_values(array_unique($component['slots'])),
            'island' => $component['island'],
        ], $map->all());
    }

    /**
     * What the site has, so that an agent need not open every file. Only config/site.php is run,
     * so it works on a site that does not compile; what cannot be read is listed in "problems".
     * @return array{site: array, pages: list<array>, layouts: list<array>, components: list<array>, app: list<array>, client: list<array>, public: list<string>, problems: list<\Mortise\Diagnostic>}
     */
    public function context(): array
    {
        $context = ['site' => [], 'pages' => [], 'layouts' => [], 'components' => [], 'app' => [], 'client' => [], 'public' => [], 'problems' => []];
        $problem = static function (string $file, int $line, string $message, Code $code = Code::Build) use (&$context): void {
            $context['problems'][] = new Diagnostic($code->value, $file, $line, $message, $code->fix());
        };
        $contents = function (string $file) use ($problem): ?string {
            $source = @file_get_contents("{$this->root}/$file");
            if ($source === false) {
                $problem($file, 1, "$file cannot be read");

                return null;
            }

            return $source;
        };
        $read = function (string $file, \Closure $use) use (&$context, $contents): void {
            if (($source = $contents($file)) === null) {
                return;
            }
            try {
                $use($source);
            } catch (CompileError $e) {
                array_push($context['problems'], ...$e->diagnostics);
            }
        };
        $props = static fn (array $declarations) => array_values(array_map(
            static fn ($p) => "{$p->type} \${$p->name}" . ($p->default === null ? '' : " = {$p->default}"),
            $declarations,
        ));

        // What the config prints is not part of the answer.
        $level = ob_get_level();
        ob_start();
        try {
            $config = is_file("{$this->root}/config/site.php") ? require "{$this->root}/config/site.php" : [];
            // Only what the framework reads: a project may keep other things there.
            $context['site'] = array_intersect_key(is_array($config) ? $config : [], array_flip(['url', 'name', 'language', 'image', 'logo']));
        } catch (\Throwable $e) {
            $problem('config/site.php', $e->getLine(), $e->getMessage());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $router = new Router();
        foreach ($this->sources('src/pages', '.mor') as $file) {
            $read($file, function (string $source) use ($file, &$context, $props, $router, $problem): void {
                $blocks = BlockSplitter::split($source, $file);
                $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
                if ($file !== 'src/pages/404.mor') {
                    try {
                        $router->add(Router::pattern(substr($file, strlen('src/pages/'))), $file);
                    } catch (\InvalidArgumentException $e) {
                        $problem($file, 1, $e->getMessage());
                    }
                }
                $context['pages'][] = [
                    'url' => $file === 'src/pages/404.mor' ? null : Router::pattern(substr($file, strlen('src/pages/'))),
                    'file' => $file,
                    'layout' => $server->layout ?? 'main',
                    'props' => $props($server->props),
                ] + array_filter([
                    'dynamic' => $server->dynamic,
                    'form' => (bool) array_filter($server->methods, static fn ($m) => strtolower($m->name) === 'submit'),
                ]);
            });
        }
        foreach (['layouts', 'components'] as $folder) {
            // One map for the folder, so that a name taken twice is noticed.
            $map = new ComponentMap();
            foreach ($this->sources("src/$folder", '.mor') as $file) {
                $read($file, function (string $source) use ($folder, $file, &$context, $props, $map): void {
                    // A layout is not a tag, so its name has no rules to keep.
                    $names = $folder === 'layouts' ? new ComponentMap() : $map;
                    $names->add($folder === 'layouts' ? 'Layout' : basename($file, '.mor'), $file, $source);
                    $all = $names->all();
                    $found = end($all);
                    $blocks = BlockSplitter::split($source, $file);
                    // What PHP sends the browser, so that a page knows what to pass in.
                    $block = $blocks->live === null ? null : LiveParser::block($blocks->live, $file, $blocks->liveLine);
                    $live = $block === null ? null
                        : ['fromServer' => (object) array_map(strval(...), $block->fromServer)]
                        + array_filter(['shared' => $block->shared ? (object) array_combine($names = array_keys($block->shared), array_map(fn ($name) => (isset($block->saved[$name]) ? 'saved ' : '') . $block->shared[$name][1], $names)) : null])
                        + array_filter(['fetch' => $block->fetch ? (object) array_map(fn (array $one) => (string) $one[1], $block->fetch) : null])
                        // By text, so that a component that does not compile still says it.
                        + array_filter(['emits' => preg_match_all("/\\bemit\\(\\s*'([a-z][A-Za-z]*)'/", $blocks->live . $blocks->markup, $sent) ? array_values(array_unique($sent[1])) : null]);
                    $context[$folder][] = [
                        'name' => basename($file, '.mor'),
                        'file' => $file,
                        'props' => $props($found['props']),
                        'slots' => array_values(array_unique($found['slots'])),
                    ] + array_filter(['island' => $found['island'], 'live' => $live]);
                });
            }
        }
        foreach ($this->sources('src/app', '.php') as $file) {
            if (($code = $contents($file)) === null) {
                continue;
            }
            // Without valid PHP there is no telling a signature from a body.
            try {
                \PhpToken::tokenize($code, TOKEN_PARSE);
            } catch (\ParseError $e) {
                $problem($file, $e->getLine(), $e->getMessage());
                continue;
            }
            $context['app'][] = ['file' => $file, 'declares' => self::declared($code)];
        }
        foreach ($this->sources('src/client', '.js') as $file) {
            if (($code = $contents($file)) !== null) {
                $context['client'][] = ['file' => $file, 'exports' => self::exported($code)];
            }
        }
        $public = array_values(array_filter(
            array_keys(Files::all("{$this->root}/public")),
            static fn (string $name) => !preg_match('~(^|/)\.(?!well-known/)~', $name),
        ));
        // A folder of photographs would be most of the answer.
        $context['public'] = count($public) > 200 ? [...array_slice($public, 0, 200), 'and ' . (count($public) - 200) . ' more'] : $public;

        return $context;
    }

    /** @return list<string> paths from the root */
    private function sources(string $folder, string $extension): array
    {
        $names = array_filter(array_keys(Files::all("{$this->root}/$folder")), static fn (string $name) => str_ends_with($name, $extension));

        return array_values(array_map(static fn (string $name) => "$folder/$name", $names));
    }

    /** @return list<string> the namespace, classes and callable functions of a PHP file, as written, without bodies */
    private static function declared(string $code): array
    {
        $all = \PhpToken::tokenize($code);
        // Significant tokens, each at its place among all of them.
        $tokens = array_filter($all, static fn (\PhpToken $t) => !$t->isIgnorable());
        $at = array_keys($tokens);
        $tokens = array_values($tokens);
        $modifiers = [T_FINAL, T_ABSTRACT, T_READONLY, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC];
        $found = [];
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $previous = $tokens[$i - 1] ?? null;
            // What an anonymous class holds cannot be called by anyone else.
            if ($token->is(T_CLASS) && $previous?->is([T_NEW, T_READONLY]) && ($previous->is(T_NEW) || $tokens[$i - 2]->is(T_NEW))) {
                for ($depth = 0; ++$i < $count;) {
                    $depth += $tokens[$i]->text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : ($tokens[$i]->text === '}' ? -1 : 0);
                    if ($depth === 0 && $tokens[$i]->text === '}') {
                        break;
                    }
                }
                continue;
            }
            $name = $tokens[$i + 1] ?? null;
            $name = $name?->text === '&' ? $tokens[$i + 2] ?? null : $name;
            // "::class", "use function" and closures declare nothing. A method may be named like a keyword.
            if (!$token->is([T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_FUNCTION])
                || $previous?->is([T_USE, T_DOUBLE_COLON]) || !preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff\\\\]*$/', $name?->text ?? '')) {
                continue;
            }
            for ($from = $i; $from > 0 && $tokens[$from - 1]->is($modifiers); $from--) {
            }
            if (array_filter(array_slice($tokens, $from, $i - $from), static fn (\PhpToken $t) => $t->is([T_PROTECTED, T_PRIVATE]))) {
                continue;
            }
            for ($to = $i, $depth = 0; $to < $count - 1; $to++) {
                $depth += ['(' => 1, ')' => -1][$tokens[$to]->text] ?? 0;
                if ($depth === 0 && in_array($tokens[$to]->text, ['{', ';'], true)) {
                    break;
                }
            }
            $text = '';
            for ($j = $at[$from]; $j < $at[$to]; $j++) {
                $text .= $all[$j]->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $all[$j]->text;
            }
            $found[] = trim(preg_replace('/\s+/', ' ', $text));
        }

        return $found;
    }

    /** @return list<string> the names a module exports, "default" included */
    private static function exported(string $code): array
    {
        // shortcut: comments by pattern, not by parsing; "/*" inside a string would hide what follows.
        $code = preg_replace('~/\*.*?\*/|^\s*//[^\n]*~ms', '', $code) ?? $code;
        preg_match_all('/^\s*export\s+(?:(default)\b|(?:async\s+)?(?:function\b\s*\*?|const\b|let\b|var\b|class\b)\s*([\w$]+)|\{([^}]*)\})/m', $code, $matches, PREG_SET_ORDER);
        $names = [];
        foreach ($matches as $m) {
            foreach (isset($m[3]) ? explode(',', $m[3]) : [$m[2] ?? $m[1]] as $name) {
                // "a as b" is known outside as b.
                $words = preg_split('/\s+/', trim($name));
                $names[] = end($words);
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /** @return string the file written */
    public function makePage(string $name): string
    {
        $name = preg_replace('/\.mor$/', '', $name);
        if (!preg_match('~^((\[[A-Za-z_]\w*\]|[\p{L}\p{M}\p{N}_-]+)(/|$))+$~Du', $name) || str_ends_with($name, '/')) {
            throw new \InvalidArgumentException("'$name' is not a page path such as about, blog/index or blog/[slug]");
        }
        preg_match_all('/\[(\w+)\]/', $name, $parameters);
        $server = '';
        foreach ($parameters[1] as $parameter) {
            $server .= "  prop string \$$parameter;\n";
        }
        if ($parameters[1]) {
            $server .= "\n  // One entry for each page to build.\n  static function paths(): array\n  {\n      return [];\n  }\n\n";
        }
        // blog/index is the page of the folder, so the folder is what it is called.
        $path = basename($name) === 'index' && dirname($name) !== '.' ? dirname($name) : $name;
        $words = fn (string $part) => ucfirst(trim(str_replace(['-', '_', '[', ']'], [' ', ' ', '', ''], $part)));
        $title = $words(basename($path));
        // Two folders can hold a page of the same name, so the folder is in the title too.
        $above = dirname($path) === '.' ? '' : basename(dirname($path));
        if ($above !== '' && !str_contains($above, '[')) {
            $title .= ' | ' . $words($above);
        }
        // Each entry of a [parameter] page needs its own words.
        $values = implode('', array_map(fn (string $parameter) => " {\$this->$parameter}", $parameters[1]));

        // The same rules as the build: reserved and repeated names, and no two pages for one address.
        try {
            ServerBlock::parse($server, 1, "src/pages/$name.mor");
        } catch (CompileError $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
        $router = new Router();
        foreach (array_keys(Files::all("{$this->root}/src/pages")) as $existing) {
            str_ends_with($existing, '.mor') && $router->add(Router::pattern($existing), $existing);
        }
        $router->add(Router::pattern("$name.mor"), $name);
        // No two pages have the same address, so no two new pages have one description.
        $address = Router::pattern("$name.mor");

        return $this->create("src/pages/$name.mor", <<<PAGE
        <Server>
        $server  function head(Head \$head): void
          {
              \$head->title("$title$values");
              \$head->description("Say in one sentence what $address$values offers.");
          }
        </Server>

        <h1>$title</h1>

        PAGE);
    }

    /** @return string the file written */
    public function makeComponent(string $name): string
    {
        $name = preg_replace('/\.mor$/', '', $name);
        if (!preg_match('~^([\w-]+/)*[A-Z]\w*$~D', $name) || strcasecmp(basename($name), 'Image') === 0) {
            throw new \InvalidArgumentException("'$name' is not a component name such as Card or form/Input (\"Image\" is built in)");
        }
        // The tag is the file name alone, wherever the file is.
        foreach (array_keys(Files::all("{$this->root}/src/components")) as $existing) {
            if (strcasecmp(basename($existing, '.mor'), basename($name)) === 0) {
                throw new \InvalidArgumentException("src/components/$existing already answers to <" . basename($name) . '>');
            }
        }

        return $this->create("src/components/$name.mor", <<<'COMPONENT'
        <Server>
          prop string $title;
        </Server>

        <section>
          <h2>{$title}</h2>
        </section>

        COMPONENT);
    }

    /**
     * Copies the framework's language reference and skills over the project's.
     * @return list<string> the files written
     */
    public function sync(string $from, string $into = ''): array
    {
        $copied = [];
        foreach (Files::all($from) as $name => $path) {
            $name = $into . $name;
            $to = $this->target($name);
            // A link would send the write somewhere else.
            if (is_link($to)) {
                unlink($to);
            }
            Files::copy($path, $to);
            $copied[] = $name;
        }

        return $copied;
    }

    /** A project from before src/: nothing but "upgrade" may work on it. */
    public function outdated(): ?Diagnostic
    {
        if (!is_dir("{$this->root}/pages") || is_dir("{$this->root}/src/pages")) {
            return null;
        }

        return new Diagnostic(Code::Build->value, 'pages', 1, 'This project has the layout of 0.9: pages, components, layouts, app and client are now under src/',
            'Commit or copy the project, then run vendor/bin/mortise upgrade.');
    }

    /** @return list<string> the files written, from the project's top */
    public function guides(): array
    {
        return [
            ...$this->sync(__DIR__ . '/../../ai', 'docs/mortise/'),
            ...$this->sync(__DIR__ . '/../../../../skills/mortise-website', 'docs/mortise/website/'),
        ];
    }

    /**
     * Copies the starter site into the project. A file that is there stays as it is.
     * @return array{list<string>, list<string>} the files written, and those kept
     */
    public function init(string $from): array
    {
        $written = $kept = [];
        foreach (Files::all($from) as $name => $path) {
            $to = $this->target($name);
            if (file_exists($to) || is_link($to)) {
                $kept[] = $name;
                continue;
            }
            Files::copy($path, $to);
            $written[] = $name;
        }

        // So that an update of the framework brings its docs along. Scripts of your own are left alone.
        $file = "{$this->root}/composer.json";
        $config = is_file($file) ? json_decode(file_get_contents($file)) : null;
        if (is_object($config) && !isset($config->scripts)) {
            $config->scripts = ['post-update-cmd' => '@php vendor/bin/mortise sync'];
            file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        return [$written, $kept];
    }

    /** Where a file of the framework goes; a linked folder on the way must not lead elsewhere. */
    private function target(string $name): string
    {
        $to = "{$this->root}/$name";
        for ($parent = dirname($to); !file_exists($parent) && !is_link($parent); $parent = dirname($parent)) {
        }
        if (!str_starts_with(Files::real($parent) . '/', Files::real($this->root) . '/')) {
            throw new \InvalidArgumentException("$name leads out of the project through a link; remove the link");
        }

        return $to;
    }

    private function create(string $file, string $content): string
    {
        $path = "{$this->root}/$file";
        if (file_exists($path) || is_link($path)) {
            throw new \InvalidArgumentException("$file already exists");
        }
        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
        file_put_contents($path, $content);

        return $file;
    }
}
