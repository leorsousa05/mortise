<?php
namespace Mortise\Cli;

use Mortise\Build\Files;
use Mortise\CompileError;
use Mortise\Compiler\ComponentMap;
use Mortise\Compiler\ServerBlock;
use Mortise\Http\Router;

/** The commands that read or add files in a project. */
final class Project
{
    public function __construct(private readonly string $root) {}

    /** @return list<array{name: string, file: string, props: list<array>, slots: list<string>, island: bool}> */
    public function components(): array
    {
        $map = new ComponentMap();
        foreach (Files::all("{$this->root}/components") as $name => $path) {
            if (str_ends_with($name, '.mor')) {
                $map->add(basename($name, '.mor'), "components/$name", file_get_contents($path));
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
            ServerBlock::parse($server, 1, "pages/$name.mor");
        } catch (CompileError $e) {
            throw new \InvalidArgumentException($e->getMessage());
        }
        $router = new Router();
        foreach (array_keys(Files::all("{$this->root}/pages")) as $existing) {
            str_ends_with($existing, '.mor') && $router->add(Router::pattern($existing), $existing);
        }
        $router->add(Router::pattern("$name.mor"), $name);
        // No two pages have the same address, so no two new pages have one description.
        $address = Router::pattern("$name.mor");

        return $this->create("pages/$name.mor", <<<PAGE
        <server>
        $server  function head(Head \$head): void
          {
              \$head->title("$title$values");
              \$head->description("Say in one sentence what $address$values offers.");
          }
        </server>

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
        foreach (array_keys(Files::all("{$this->root}/components")) as $existing) {
            if (strcasecmp(basename($existing, '.mor'), basename($name)) === 0) {
                throw new \InvalidArgumentException("components/$existing already answers to <" . basename($name) . '>');
            }
        }

        return $this->create("components/$name.mor", <<<'COMPONENT'
        <server>
          prop string $title;
        </server>

        <section>
          <h2>{$title}</h2>
        </section>

        COMPONENT);
    }

    /**
     * Copies the framework's language reference and skills over the project's.
     * @return list<string> the files written
     */
    public function sync(string $from): array
    {
        $copied = [];
        foreach (Files::all($from) as $name => $path) {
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
        if (!str_starts_with(realpath($parent) . '/', realpath($this->root) . '/')) {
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
