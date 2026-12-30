<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

final class BlockSplitter
{
    public static function split(string $src, string $file): Blocks
    {
        // A byte order mark would hide a <server> on the first line and publish it as markup.
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $blocks = new Blocks();
        $done = 0;
        // Blocks open at the very start of a line; an indented tag is markup.
        while (preg_match('/^<(server|style|client)>/m', $src, $m, PREG_OFFSET_CAPTURE, $done)) {
            [$open, $start] = $m[0];
            $name = $m[1][0];
            $line = substr_count($src, "\n", 0, $start) + 1;
            if ($blocks->$name !== null) {
                throw CompileError::at(Code::DuplicateBlock, $file, $line, "Second <$name> block");
            }
            $from = $start + strlen($open);
            $to = self::closing($src, $from, $name)
                ?? throw CompileError::at(Code::UnclosedBlock, $file, $line, "Unclosed <$name>");
            $end = $to + strlen("</$name>");

            $blocks->$name = substr($src, $from, $to - $from);
            $blocks->{$name . 'Line'} = $line;
            $blocks->markup .= substr($src, $done, $start - $done)
                . str_repeat("\n", substr_count($src, "\n", $start, $end - $start));
            $done = $end;
        }
        $blocks->markup .= substr($src, $done);

        return $blocks;
    }

    private static function closing(string $src, int $from, string $name): ?int
    {
        if ($name === 'server') {
            return self::closingServer($src, $from);
        }
        $pattern = $name === 'style' ? '~</style>~' : '~</client>(?=[ \t\r]*$)~m';

        return preg_match($pattern, $src, $m, PREG_OFFSET_CAPTURE, $from) ? $m[0][1] : null;
    }

    /** PHP's tokenizer skips any </server> written inside a string or comment. */
    private static function closingServer(string $src, int $from): ?int
    {
        $prefix = '<?php ';
        $tokens = \PhpToken::tokenize($prefix . substr($src, $from));
        foreach ($tokens as $i => $token) {
            if ($token->text === '<'
                && ($tokens[$i + 1]->text ?? '') === '/'
                && ($tokens[$i + 2]->text ?? '') === 'server'
                && ($tokens[$i + 3]->text ?? '') === '>') {
                return $from + $token->pos - strlen($prefix);
            }
        }

        return null;
    }
}
