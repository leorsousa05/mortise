<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

final class BlockSplitter
{
    public static function split(string $src, string $file): Blocks
    {
        // A byte order mark would hide a <Server> on the first line and publish it as markup.
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $blocks = new Blocks();
        $done = 0;
        // Blocks open at the very start of a line; an indented tag is markup.
        while (preg_match('/^<(Server|style|Live|Client)>/m', $src, $m, PREG_OFFSET_CAPTURE, $done)) {
            [$open, $start] = $m[0];
            $tag = $m[1][0];
            $name = strtolower($tag);
            $line = substr_count($src, "\n", 0, $start) + 1;
            if ($blocks->$name !== null) {
                throw CompileError::at(Code::DuplicateBlock, $file, $line, "Second <$tag> block");
            }
            $from = $start + strlen($open);
            $to = self::closing($src, $from, $tag)
                ?? throw CompileError::at(Code::UnclosedBlock, $file, $line, "Unclosed <$tag>");
            $end = $to + strlen("</$tag>");

            $blocks->$name = substr($src, $from, $to - $from);
            $blocks->{$name . 'Line'} = $line;
            $blocks->markup .= substr($src, $done, $start - $done)
                . str_repeat("\n", substr_count($src, "\n", $start, $end - $start));
            $done = $end;
        }
        $blocks->markup .= substr($src, $done);

        // "<style scoped>" from other tools: left in the markup, it would be reported as something else.
        // A line inside a comment or a quoted attribute is not a tag.
        $markup = preg_replace_callback('/<!--.*?-->|="[^"<>]*+(?:<(?:[Ss]erver|style|[Ll]ive|[Cc]lient)[^"]*+)?"/s', static fn (array $m) => str_repeat("\n", substr_count($m[0], "\n")), $blocks->markup);
        if (preg_match('/^<(server|live|client)[ \t>]/m', $markup, $m, PREG_OFFSET_CAPTURE)) {
            $old = $m[1][0];
            throw CompileError::at(['server' => Code::ServerSyntax, 'live' => Code::LiveSyntax, 'client' => Code::BadClient][$old], $file, substr_count($markup, "\n", 0, $m[0][1]) + 1, "<$old> is now written <" . ucfirst($old) . '>');
        }
        if (preg_match('/^<(Server|style|Live|Client)[ \t][^>\n]*>/m', $markup, $m, PREG_OFFSET_CAPTURE)) {
            $name = $m[1][0];
            $code = ['Server' => Code::ServerSyntax, 'style' => Code::BadStyle, 'Live' => Code::LiveSyntax, 'Client' => Code::BadClient][$name];
            throw CompileError::at($code, $file, substr_count($markup, "\n", 0, $m[0][1]) + 1, "<$name> takes no attributes: write just <$name>"
                . ($name === 'style' ? '; its rules already apply to this file only' : ''));
        }

        return $blocks;
    }

    private static function closing(string $src, int $from, string $name): ?int
    {
        if ($name === 'Server') {
            return self::closingServer($src, $from);
        }
        $pattern = $name === 'style' ? '~</style>~' : "~</$name>(?=[ \\t\\r]*$)~m";

        return preg_match($pattern, $src, $m, PREG_OFFSET_CAPTURE, $from) ? $m[0][1] : null;
    }

    /** PHP's tokenizer skips any </Server> written inside a string or comment. */
    private static function closingServer(string $src, int $from): ?int
    {
        $prefix = '<?php ';
        $tokens = \PhpToken::tokenize($prefix . substr($src, $from));
        foreach ($tokens as $i => $token) {
            if ($token->text === '<'
                && ($tokens[$i + 1]->text ?? '') === '/'
                && ($tokens[$i + 2]->text ?? '') === 'Server'
                && ($tokens[$i + 3]->text ?? '') === '>') {
                return $from + $token->pos - strlen($prefix);
            }
        }

        return null;
    }
}
