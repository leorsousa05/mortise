<?php
namespace Mortise\Build;

/** Where the __DIR__ and __FILE__ of a site's own PHP point. */
final class OwnPaths
{
    /** Names that belong at the top of the project: a path that finds one under src/ was written for the old layout. */
    private const TOP = ['config', 'data', 'dist', 'docs', 'public', 'storage', 'tests', 'vendor'];

    /**
     * shortcut: __DIR__ kept in a variable, or joined with DIRECTORY_SEPARATOR, is not followed; follow assignments
     * if that shows up.
     *
     * @param string $file the path of the code from the project's top, such as src/app/Shop/Cart.php
     * @return list<array{line: int, out: bool}> each use, and whether it leads out of the source folders
     */
    public static function uses(string $code, string $file): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t) => !$t->isIgnorable()));
        $found = [];
        foreach ($tokens as $at => $token) {
            if ($token->is([T_DIR, T_FILE])) {
                $found[] = ['line' => $token->line, 'out' => self::leaves($tokens, $at, $file)];
            }
        }

        return $found;
    }

    /** @param list<\PhpToken> $tokens */
    private static function leaves(array $tokens, int $at, string $file): bool
    {
        // Folders from src/ down to where the path points.
        $path = array_slice(explode('/', $tokens[$at]->is(T_DIR) ? dirname($file) : $file), 1);
        $above = false;
        $up = static function () use (&$path, &$above): void {
            $above = array_pop($path) === null || $above;
        };
        for ($start = $at, $end = $at + 1; isset($tokens[$end]); ) {
            $next = $tokens[$end]->text;
            if ($next === '.' && ($literal = self::literal($tokens, $end + 1)) !== null) {
                foreach (preg_split('~[/\\\\]+~', $literal[0], -1, PREG_SPLIT_NO_EMPTY) as $part) {
                    match ($part) { '.' => null, '..' => $up(), default => $path[] = $part };
                }
                if (!$literal[1]) {
                    break;
                }
                $end += 2;
            } elseif (($next === ')' || $next === ',') && ($tokens[$start - 1]->text ?? '') === '('
                && strcasecmp(ltrim($tokens[$start - 2]->text ?? '', '\\'), 'dirname') === 0) {
                $levels = 1;
                if ($next === ',' && $tokens[$end + 1]->is(T_LNUMBER)) {
                    $levels = (int) $tokens[$end + 1]->text;
                    $end += 2;
                }
                for ($i = 0; $i < $levels; $i++) {
                    $up();
                }
                $start -= 2;
                $end++;
            } else {
                break;
            }
        }

        return $above || $path === [] || in_array($path[0], self::TOP, true);
    }

    /**
     * @param list<\PhpToken> $tokens
     * @return ?array{string, bool} the text that is written out, and whether that is the whole string
     */
    private static function literal(array $tokens, int $at): ?array
    {
        if ($tokens[$at]?->is(T_CONSTANT_ENCAPSED_STRING)) {
            return [substr($tokens[$at]->text, 1, -1), true];
        }

        return $tokens[$at]->text === '"' && $tokens[$at + 1]->is(T_ENCAPSED_AND_WHITESPACE) ? [$tokens[$at + 1]->text, false] : null;
    }
}
