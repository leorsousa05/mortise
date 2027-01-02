<?php
namespace Mortise\Cli;

use Mortise\Build\Files;
use Mortise\Build\OwnPaths;
use Mortise\Code;
use Mortise\Diagnostic;

/** Takes a 0.9 project into the layout with src/. Everything is decided first, so that a dry run says what a run does. */
final class Upgrade
{
    /** "pages" goes last: while it is still at the top, a stopped upgrade counts as an old project and runs again. */
    private const FOLDERS = ['app', 'client', 'components', 'layouts', 'pages'];
    private const OLD = '(?:app|client|components|layouts|pages)';

    /** @param ?\Closure(string, string): void $move Files::move(); given by tests to make one fail */
    public function __construct(private readonly string $root, private readonly ?\Closure $move = null) {}

    /**
     * Reads only. Paths are those after the move.
     * @return array{moves: array<string, string>, edits: array<string, string>, removes: list<string>, guides: bool, cache: bool, reports: list<Diagnostic>}
     * @throws \InvalidArgumentException when nothing may be changed
     */
    public function plan(): array
    {
        $done = is_dir("{$this->root}/src/pages");
        $old = !$done && is_dir("{$this->root}/pages");
        if (!$old && !$done) {
            throw new \InvalidArgumentException('There is no pages/ or src/pages/ here: run it in the folder of the project');
        }
        if (is_dir("{$this->root}/pages") && $done) {
            throw new \InvalidArgumentException('pages/ and src/pages/ both exist; keep one of them, then run this again');
        }
        foreach ([...self::FOLDERS, 'src', 'docs', 'docs/mortise', 'skills', 'skills/mortise-website', 'skills/mortise-website/references'] as $folder) {
            if (Files::isLink("{$this->root}/$folder")) {
                throw new \InvalidArgumentException("$folder is a link; replace it with the folder it points to, then run this again");
            }
        }
        $moves = [];
        foreach ($old ? self::FOLDERS : [] as $folder) {
            if (!is_dir("{$this->root}/$folder")) {
                continue;
            }
            if (file_exists("{$this->root}/src/$folder")) {
                throw new \InvalidArgumentException("$folder/ and src/$folder/ both exist; keep one of them, then run this again");
            }
            $moves[$folder] = "src/$folder";
        }
        if ($old && file_exists("{$this->root}/docs/mortise")) {
            throw new \InvalidArgumentException('docs/mortise/ already exists; move it away, then run this again');
        }

        [$edits, $reports] = $this->code($moves);
        foreach (['AGENTS.md', 'CLAUDE.md', '.gitignore'] as $file) {
            if (!is_file($path = "{$this->root}/$file")) {
                continue;
            }
            $text = file_get_contents($path);
            $new = $file === '.gitignore' ? self::ignored($text) : self::instructions($text);
            if ($new === $text) {
                continue;
            }
            // A link would send the write somewhere else.
            if (is_link($path)) {
                $reports[] = self::report(Code::Build, $file, 1, "$file is a link and names old folders; change it yourself");
            } elseif (!is_writable($path)) {
                throw new \InvalidArgumentException("$file cannot be written; allow it, then run this again");
            } else {
                $edits[$file] = $new;
            }
        }

        $removes = [];
        // 0.9.1 shipped looks.md; "sync" never removed it.
        $shipped = ['references/looks.md', ...array_keys(Files::all(__DIR__ . '/../../../../skills/mortise-website'))];
        foreach (['LANGUAGE.md', 'LIVE.md', ...array_map(static fn (string $name) => "skills/mortise-website/$name", $shipped)] as $file) {
            // A file of the owner's can have the name of a guide: the framework's start with their titles.
            $theirs = static fn (string $path) => !str_contains($file, '/') && !preg_match('/^# (Mortise|Live components)\b/', (string) file_get_contents($path, length: 40));
            if (is_file($path = "{$this->root}/$file") && !$theirs($path)) {
                $removes[] = $file;
            }
        }

        return ['moves' => $moves, 'edits' => $edits, 'removes' => $removes,
            'guides' => $moves || $removes || !is_dir("{$this->root}/docs/mortise"),
            'cache' => is_dir("{$this->root}/.mortise-cache"), 'reports' => $reports];
    }

    /**
     * @param array{moves: array<string, string>, edits: array<string, string>, removes: list<string>, guides: bool, cache: bool} $plan
     * @return list<Diagnostic> what could not be finished
     */
    public function apply(array $plan): array
    {
        $this->move($plan['moves']);
        // Everything from here on can be done again, so a second run finishes what was stopped.
        foreach ($plan['edits'] as $file => $text) {
            if (@file_put_contents("{$this->root}/$file", $text) === false) {
                throw new \RuntimeException("Could not write $file; run this again when it can be written");
            }
        }
        if ($plan['guides']) {
            (new Project($this->root))->guides();
        }
        foreach ($plan['removes'] as $file) {
            if (!@unlink("{$this->root}/$file")) {
                throw new \RuntimeException("Could not remove $file; run this again when it can be removed");
            }
        }
        foreach (['skills/mortise-website/references', 'skills/mortise-website', 'skills'] as $folder) {
            if ($plan['removes'] && is_dir($path = "{$this->root}/$folder") && count(scandir($path)) === 2) {
                rmdir($path);
            }
        }
        $left = [];
        if ($plan['cache']) {
            // A running "mortise dev" holds files there.
            try {
                @Files::delete("{$this->root}/.mortise-cache");
            } catch (\Throwable) {
            }
            clearstatcache();
            if (is_dir("{$this->root}/.mortise-cache")) {
                $left[] = self::report(Code::Build, '.mortise-cache', 1, 'The old cache is in use; delete the folder yourself');
            }
        }

        return $left;
    }

    /** @param array<string, string> $moves */
    private function move(array $moves): void
    {
        if (!$moves) {
            return;
        }
        $move = $this->move ?? Files::move(...);
        $made = !is_dir("{$this->root}/src");
        $made && mkdir("{$this->root}/src");
        $done = [];
        try {
            foreach ($moves as $from => $to) {
                $move("{$this->root}/$from", "{$this->root}/$to");
                $done[$from] = $to;
            }
        } catch (\Throwable $e) {
            $stuck = [];
            foreach (array_reverse($done) as $from => $to) {
                try {
                    $move("{$this->root}/$to", "{$this->root}/$from");
                } catch (\Throwable) {
                    $stuck[] = $to;
                }
            }
            $made && !$stuck && rmdir("{$this->root}/src");
            throw new \RuntimeException($e->getMessage() . ($stuck ? '. Still moved: ' . implode(', ', $stuck) : '. Nothing was changed')
                . '. Close what has the folder open, such as "mortise dev" or an editor, and run this again', 0, $e);
        }
    }

    /**
     * The one form that is rewritten, and every other path a person has to look at.
     * @param array<string, string> $moves
     * @return array{array<string, string>, list<Diagnostic>}
     */
    private function code(array $moves): array
    {
        $files = [];
        foreach (self::FOLDERS as $folder) {
            $now = isset($moves[$folder]) ? $folder : "src/$folder";
            foreach (Files::all("{$this->root}/$now") as $name => $path) {
                $files["src/$folder/$name"] = $path;
            }
        }
        // Any PHP of the project can reach into a folder that moves. Packages, builds and visitors' data are not its code.
        $not = ['.', '..', 'src', 'vendor', 'dist', 'node_modules', 'storage', 'docs', ...self::FOLDERS];
        foreach (array_diff(scandir($this->root), $not) as $folder) {
            if ($folder[0] === '.') {
                continue;
            }
            foreach (Files::all("{$this->root}/$folder") as $name => $path) {
                $files["$folder/$name"] = $path;
            }
        }
        foreach (glob("{$this->root}/*.php") as $path) {
            $files[basename($path)] = $path;
        }

        $edits = $reports = [];
        foreach ($files as $file => $path) {
            if (str_ends_with($file, '.mor')) {
                foreach (file($path) as $number => $line) {
                    if (preg_match('/__(DIR|FILE)__/', $line)) {
                        $reports[] = self::pathReport($file, $number + 1);
                    }
                }
                continue;
            }
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            $code = file_get_contents($path);
            // Writing through a link would change a file that other projects may share.
            if (preg_match('~^src/app/[^/]+$~', $file) && !is_link($path) && ($new = OwnPaths::useRoot($code)) !== $code) {
                $edits[$file] = $code = $new;
            }
            foreach (OwnPaths::uses($code, $file) as $use) {
                $reports[] = self::pathReport($file, $use['line']);
            }
            if (!str_starts_with($file, 'src/')) {
                foreach (\PhpToken::tokenize($code) as $token) {
                    if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                        && preg_match('~^' . self::OLD . '/|/' . self::OLD . '(/|$)~', trim($token->text, '\'"'))) {
                        $reports[] = self::report(Code::Build, $file, $token->line, 'This names a folder that is now under src/');
                    }
                }
            }
        }

        return [$edits, [...$reports, ...$this->autoload()]];
    }

    /** @return list<Diagnostic> */
    private function autoload(): array
    {
        if (!is_file($file = "{$this->root}/composer.json")) {
            return [];
        }
        $text = file_get_contents($file);
        $config = json_decode($text, true);
        $autoload = [$config['autoload'] ?? [], $config['autoload-dev'] ?? []];
        $reports = [];
        array_walk_recursive($autoload, static function (mixed $value) use ($text, &$reports): void {
            if (is_string($value) && preg_match('~^(\./)?' . self::OLD . '(/|$)~', $value)) {
                $at = strpos($text, "\"$value\"");
                $at = $at === false ? strpos($text, json_encode($value)) : $at;
                $line = substr_count($text, "\n", 0, (int) $at) + 1;
                $reports[] = self::report(Code::Build, 'composer.json', $line, "'$value' is now under src/");
            }
        });

        return $reports;
    }

    private static function instructions(string $text): string
    {
        return preg_replace(
            ['~skills/mortise-website/~', '~(?<![\w./-])(LANGUAGE|LIVE)\.md~', '~\.mortise-cache~',
                '~(?<![\w./-])(pages|components|layouts|app)/~', '~(?<![\w./-])client/(?![\w.-])~'],
            ['docs/mortise/website/', 'docs/mortise/$1.md', '.mortise', 'src/$1/', 'src/client/'],
            $text,
        );
    }

    /** So that a file that was ignored stays ignored. */
    private static function ignored(string $text): string
    {
        return preg_replace(['~\.mortise-cache~', '~^(!?/?)(' . self::OLD . '/)~m', '~^(!?/)(' . self::OLD . ')(?=\r?$)~m'], ['.mortise', '$1src/$2', '$1src/$2'], $text);
    }

    private static function pathReport(string $file, int $line): Diagnostic
    {
        return self::report(Code::OutsideSource, $file, $line, 'This path is built on __DIR__: look at where it points now');
    }

    private static function report(Code $code, string $file, int $line, string $message): Diagnostic
    {
        return new Diagnostic($code->value, $file, $line, $message, $code === Code::Build ? 'Change it by hand.' : $code->fix());
    }
}
