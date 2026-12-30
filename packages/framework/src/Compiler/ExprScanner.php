<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

final class ExprScanner
{
    /** Position of the `}` that closes the expression starting at $from. */
    public static function end(string $src, int $from): ?int
    {
        $prefix = '<?php ';
        // shortcut: tokenizes the rest of the file for every brace; cache per file if builds get slow.
        // The markup after the closing brace is not PHP, so tokenizer warnings about it are noise.
        $depth = 0;
        foreach (@\PhpToken::tokenize($prefix . substr($src, $from)) as $token) {
            if ($token->text === '}' && $depth === 0) {
                return $from + $token->pos - strlen($prefix);
            }
            $depth += Php::depth($token);
        }

        return null;
    }

    /** Accepts exactly one PHP expression, so it cannot break out of the code around it. */
    public static function check(string $code, string $file, int $line): string
    {
        $line += substr_count($code, "\n", 0, strspn($code, " \t\r\n"));
        $code = trim($code);
        $depth = 0;
        foreach (array_slice(@\PhpToken::tokenize('<?php ' . $code), 1) as $token) {
            $at = $line + $token->line - 1;
            if ($reason = Php::superglobal($token)) {
                throw CompileError::at(Code::Superglobal, $file, $at, $reason);
            }
            if ($token->is([T_COMMENT, T_DOC_COMMENT, T_CLOSE_TAG, T_YIELD, T_YIELD_FROM, T_PRINT, T_EXIT]) || ($token->text === ';' && $depth === 0)) {
                throw CompileError::at(Code::BadExpression, $file, $at, "'{$token->text}' is not allowed in {}");
            }
            $depth += Php::depth($token);
            if ($depth < 0) {
                break;
            }
        }
        if ($code === '' || $depth !== 0 || Php::parseError("<?php ($code);")) {
            throw CompileError::at(Code::BadExpression, $file, $line, "Not a PHP expression: {$code}");
        }

        return $code;
    }
}
