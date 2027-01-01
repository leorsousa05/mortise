<?php
namespace Mortise\Compiler;

use Mortise\Live\Emitter as LiveEmitter;
use Mortise\Live\Parser as LiveParser;
use Mortise\Runtime\Islands;
use Mortise\Code;
use Mortise\CompileError;
use Mortise\Http\Request;
use Mortise\Runtime\Component;
use Mortise\Runtime\Head;

/**
 * One .mor file becomes one PHP class. Methods and markup keep their source line numbers,
 * as long as <Server> sits above the markup.
 */
final class Compiler
{
    public function __construct(private readonly ComponentMap $map, private readonly string $language = 'en') {}

    /** @return ?array{url: string, code: string} the module the build writes for a file with <Client> or <Live> */
    public static function island(string $source, string $file, string $language = 'en'): ?array
    {
        $blocks = BlockSplitter::split($source, $file);
        if ($blocks->live !== null) {
            $code = self::live($blocks, $file, $language)['module'];

            return ['url' => Islands::url($file, $code), 'code' => $code];
        }
        if ($blocks->client === null) {
            return null;
        }
        if (!self::exportsMount($blocks->client)) {
            throw CompileError::at(Code::BadClient, $file, $blocks->clientLine, '<Client> must export mount()');
        }
        $code = trim($blocks->client) . "\n";

        return ['url' => Islands::url($file, $code), 'code' => $code];
    }

    /** Good enough to catch a forgotten or misnamed export before a browser does. */
    private static function exportsMount(string $js): bool
    {
        // Strings are matched first, so that "//" inside one is not taken for a comment.
        $js = preg_replace_callback(
            '~("(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'|`(?:[^`\\\\]|\\\\.)*+`)|//[^\n]*|/\*.*?\*/~s',
            fn (array $m) => $m[1] ?? ' ',
            $js
        );
        $export = '(?:^|[;}])\s*export\s+';
        if (preg_match("~$export(?:(?:async\s+)?function\s+mount\b|(?:const|let|var)\s[^;\n]*?\bmount\s*=)~m", $js)) {
            return true;
        }
        preg_match_all("~$export\{([^}]*)\}~m", $js, $lists);
        foreach (explode(',', implode(',', $lists[1])) as $item) {
            $names = preg_split('/\s+as\s+/', trim($item));
            if (end($names) === 'mount') {
                return true;
            }
        }

        return false;
    }

    /** @return array{render: string, members: string, module: string} */
    private static function live(Blocks $blocks, string $file, string $language): array
    {
        if (str_starts_with($file, 'pages/') || str_starts_with($file, 'layouts/')) {
            throw CompileError::at(Code::LiveSyntax, $file, $blocks->liveLine, '<Live> belongs in a file in components/');
        }
        if ($blocks->client !== null) {
            throw CompileError::at(Code::LiveSyntax, $file, $blocks->clientLine, 'A component has <Live> or <Client>, not both');
        }
        $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
        $nodes = MarkupParser::parse($blocks->markup, $file, true);
        if (($nodes[0] ?? null) instanceof Node\Text) {
            $nodes[0] = new Node\Text(ltrim($nodes[0]->text));
        }
        $root = self::root($nodes, $file, $blocks->liveLine, '<Live>');

        return LiveEmitter::compile(
            LiveParser::block($blocks->live, $file, $blocks->liveLine),
            $blocks->liveLine,
            [$root],
            $root,
            $file,
            array_column([...$server->props, ...$server->state], 'name'),
            $language,
            $blocks->style === null ? null : self::mark($file),
        );
    }

    private static function mark(string $file): string
    {
        return 'data-s-' . hash('crc32b', $file);
    }

    /** The one HTML element of an island: the runtime mounts on it. */
    private static function root(array $nodes, string $file, int $line, string $block = '<Client>'): Node\Element
    {
        $content = array_values(array_filter($nodes, fn ($node) => !$node instanceof Node\Text || trim($node->text) !== ''));
        $root = $content[0] ?? null;
        if (count($content) !== 1 || !$root instanceof Node\Element || $root->tag === 'slot' || ctype_upper($root->tag[0])) {
            throw CompileError::at(Code::BadClient, $file, $line, "A file with $block needs exactly one HTML element around its markup");
        }

        return $root;
    }

    public function compile(string $source, string $file, string $class, bool $isPage = false): string
    {
        $blocks = BlockSplitter::split($source, $file);
        $server = ServerBlock::parse($blocks->server ?? '', $blocks->serverLine ?: 1, $file);
        // Said in a component or layout they would do nothing, without a word.
        if (!$isPage && ($server->dynamic || $server->layout !== null)) {
            throw CompileError::at(Code::ServerSyntax, $file, $blocks->serverLine, 'Only a page can say dynamic; or layout');
        }
        $live = $blocks->live === null ? null : self::live($blocks, $file, $this->language);
        $nodes = $live !== null ? [] : MarkupParser::parse($blocks->markup, $file);
        $errors = [];
        if (str_starts_with($file, 'layouts/') && !self::hasSlot($nodes)) {
            $errors[] = CompileError::at(Code::NoSlot, $file, 1, 'This layout has no <slot />, so every page using it comes out empty')->diagnostic;
        }
        try {
            self::unused($server, $source, $file, $isPage, $blocks->client !== null);
        } catch (CompileError $e) {
            array_push($errors, ...$e->diagnostics);
        }
        // The blank lines left where the blocks were are not output, and would shift every later line.
        if (($nodes[0] ?? null) instanceof Node\Text) {
            $nodes[0] = new Node\Text(ltrim($nodes[0]->text));
        }

        $code = '<?php declare(strict_types=1); use ' . Head::class . '; use ' . Request::class . '; '
            . 'use function Mortise\Runtime\{request, redirect, notFound, invalid}; '
            . "final class $class extends \\" . Component::class . ' { '
            . 'public const LAYOUT = ' . var_export($server->layout ?? 'main', true) . '; '
            . 'public const DYNAMIC = ' . var_export($server->dynamic, true) . '; ';

        $code .= 'public const PROPS = ' . str_replace("\n", ' ', var_export(array_column($server->props, 'type', 'name'), true)) . '; ';

        $mark = $blocks->style === null ? null : self::mark($file);
        $css = $mark === null ? '' : CssScoper::scope($blocks->style, $mark, $file, $blocks->styleLine);
        // One line, so that the CSS does not move the methods that follow off their source lines.
        $code .= 'public const CSS = ' . var_export(str_replace(["\r", "\n"], ' ', $css), true) . '; ';

        $island = $live !== null ? ['url' => Islands::url($file, $live['module'])] : self::island($source, $file);
        $root = $island === null || $live !== null ? null : self::root($nodes, $file, $blocks->clientLine);
        $code .= 'public const ISLAND = ' . var_export($island['url'] ?? '', true) . '; ';

        $assign = $declare = '';
        $variables = [];
        foreach ([...$server->props, ...$server->state] as $property) {
            $declare .= "public {$property->type} \${$property->name}; ";
            $assign .= "\${$property->name} = \$this->{$property->name}; ";
            $variables[$property->name] = true;
        }
        if ($isPage) {
            $assign .= '$errors = $this->__errors; $old = $this->__old; ';
            $variables += ['errors' => true, 'old' => true];
        }
        $code .= $declare;

        foreach ($server->methods as $method) {
            $code .= str_repeat("\n", max(0, $method->line - 1 - substr_count($code, "\n"))) . $method->code . ' ';
        }

        $code .= "public function __render(): void { $assign";
        try {
            $code .= $live['render'] ?? Emitter::body($nodes, $file, $this->map, $variables, substr_count($code, "\n") + 1, $mark, $root);
        } catch (CompileError $e) {
            array_push($errors, ...$e->diagnostics);
        }
        if ($errors) {
            throw CompileError::all($errors);
        }

        return $code . '} ' . ($live['members'] ?? '') . $this->constructor($server) . '}';
    }

    private static function hasSlot(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $inside = match (true) {
                $node instanceof Node\Element => $node->tag === 'slot' && !in_array('name', array_column($node->attributes, 'name'), true)
                    ? null : $node->children,
                $node instanceof Node\IfBlock => array_merge(...array_column($node->branches, 1)),
                $node instanceof Node\EachBlock => $node->children,
                default => [],
            };
            if ($inside === null || self::hasSlot($inside)) {
                return true;
            }
        }

        return false;
    }

    /** A misspelled hook is never called, and PHP has nothing to say about it. */
    private static function unused(ServerBlock $server, string $source, string $file, bool $isPage, bool $isIsland): void
    {
        $hooks = ['load', 'head', ...($isPage ? ['submit', 'paths', 'sample', 'layoutprops'] : []), ...($isIsland ? ['clientdata'] : [])];
        // A method can be called by a name built at run time: then nothing can be said.
        if (preg_match('/->\s*\{|\bcall_user_func|\bmethod_exists/', $source)) {
            return;
        }
        foreach ($server->methods as $method) {
            // Its own declaration is one mention; anything that calls it, by any means, is another.
            if (in_array(strtolower($method->name), $hooks, true)
                || preg_match_all('/\b' . preg_quote($method->name, '/') . '\b/iu', $source) > 1) {
                continue;
            }
            $close = array_values(array_filter($hooks, static fn (string $hook) => levenshtein(strtolower($method->name), $hook) <= 3));
            throw CompileError::at(Code::UnusedFunction, $file, $method->line, "Nothing calls {$method->name}()"
                . ($close ? ", and it is not a hook here: did you mean {$close[0]}()?" : ', and it is not a hook here'));
        }
    }

    /** Defaults are assigned here, not on the property, so any expression works. */
    private function constructor(ServerBlock $server): string
    {
        $names = array_fill_keys(array_column($server->props, 'name'), true);
        $body = 'if ($unknown = array_diff_key($props, ' . var_export($names, true) . ')) { '
            . "throw new \\InvalidArgumentException('Unknown prop: ' . implode(', ', array_keys(\$unknown))); } ";

        foreach ($server->props as $prop) {
            $key = var_export($prop->name, true);
            $fallback = $prop->default === null
                ? "throw new \\InvalidArgumentException('Missing prop: {$prop->name}');"
                : "\$this->{$prop->name} = ({$prop->default});";
            $body .= "if (array_key_exists($key, \$props)) { \$this->{$prop->name} = \$props[$key]; } else { $fallback } ";
        }
        foreach ($server->state as $state) {
            if ($state->default !== null) {
                $body .= "\$this->{$state->name} = ({$state->default}); ";
            }
        }

        return "public function __construct(array \$props = []) { $body} ";
    }
}
