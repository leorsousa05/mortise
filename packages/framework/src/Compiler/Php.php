<?php
namespace Mortise\Compiler;

/** Small helpers over PHP's own tokenizer. */
final class Php
{
    public const SUPERGLOBALS = ['$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV'];

    /** Why a token may not appear, when it reads request data or could do so under another name. */
    public static function superglobal(\PhpToken $token): ?string
    {
        if (in_array($token->text, self::SUPERGLOBALS, true)) {
            return "{$token->text} is not allowed";
        }

        return $token->text === '$' || $token->is(T_DOLLAR_OPEN_CURLY_BRACES)
            ? 'Variable variables and "${...}" are not allowed'
            : null;
    }

    /**
     * Variables an expression reads that do not exist where it reads them.
     * Closures and arrow functions have their own scope, as in PHP.
     *
     * @param array<string, mixed> $known names without "$"
     * @return list<string>
     */
    public static function unknownVariables(string $code, array $known): array
    {
        $tokens = array_values(array_filter(
            @\PhpToken::tokenize('<?php ' . $code),
            fn (\PhpToken $token) => !$token->isIgnorable()
        ));
        $unknown = [];
        self::walk($tokens, 0, count($tokens), $known + ['this' => true], $unknown);

        return array_keys($unknown);
    }

    /** Reads tokens $i up to $end in order, so a name counts only after it has been given a value. */
    private static function walk(array $tokens, int $i, int $end, array $known, array &$unknown): void
    {
        for (; $i < $end; $i++) {
            $token = $tokens[$i];
            if ($token->is([T_FN, T_FUNCTION])) {
                $i = self::closure($tokens, $i, $end, $known, $unknown) - 1;
            } elseif ($token->text === '[' || $token->is(T_LIST)) {
                // [$a, $b] = ... gives both names a value.
                $open = $token->is(T_LIST) ? $i + 1 : $i;
                $close = self::matching($tokens, $open);
                if (($tokens[$close + 1]->text ?? '') === '=') {
                    $known += self::names($tokens, $open, $close);
                }
            } elseif ($token->is([T_AS, T_CATCH])) {
                $stop = $i + 1;
                while ($stop < $end && !in_array($tokens[$stop]->text, [')', '{'], true)) {
                    $stop++;
                }
                $known += self::names($tokens, $i, $stop);
            } elseif ($token->is(T_VARIABLE) && !($i > 0 && $tokens[$i - 1]->is(T_DOUBLE_COLON))) {
                $name = substr($token->text, 1);
                if (($tokens[$i + 1]->text ?? '') === '=') {
                    $known[$name] = true;
                } elseif (!isset($known[$name])) {
                    $unknown[$name] = true;
                }
            }
        }
    }

    /** Walks one closure with its own scope and returns where it ends. */
    private static function closure(array $tokens, int $i, int $end, array $outer, array &$unknown): int
    {
        $arrow = $tokens[$i]->is(T_FN);
        while ($tokens[$i]->text !== '(') {
            $i++;
        }
        $close = self::matching($tokens, $i);
        $own = self::names($tokens, $i, $close) + ['this' => true];
        $i = $close + 1;

        if (!$arrow && $tokens[$i]->is(T_USE)) {
            $close = self::matching($tokens, $i + 1);
            foreach (self::names($tokens, $i, $close) as $name => $_) {
                if (!isset($outer[$name])) {
                    $unknown[$name] = true;
                }
                $own[$name] = true;
            }
            $i = $close + 1;
        }

        if (!$arrow) {
            while ($tokens[$i]->text !== '{') {
                $i++;
            }
            $close = self::matching($tokens, $i);
            self::walk($tokens, $i + 1, $close, $own, $unknown);

            return $close + 1;
        }

        while (!$tokens[$i]->is(T_DOUBLE_ARROW)) {
            $i++;
        }
        $depth = 0;
        for ($stop = $i + 1; $stop < $end; $stop++) {
            $depth += self::depth($tokens[$stop]);
            if ($depth < 0 || ($depth === 0 && $tokens[$stop]->text === ',')) {
                break;
            }
        }
        self::walk($tokens, $i + 1, $stop, $own + $outer, $unknown);

        return $stop;
    }

    private static function matching(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens) - 1; $i++) {
            $depth += self::depth($tokens[$i]);
            if ($depth === 0) {
                break;
            }
        }

        return $i;
    }

    /** @return array<string, true> every variable between two tokens */
    private static function names(array $tokens, int $from, int $to): array
    {
        $names = [];
        for ($i = $from; $i < $to; $i++) {
            if ($tokens[$i]->is(T_VARIABLE)) {
                $names[substr($tokens[$i]->text, 1)] = true;
            }
        }

        return $names;
    }

    /** +1 for a token that opens a bracket, -1 for one that closes it, else 0. */
    public static function depth(\PhpToken $token): int
    {
        if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
            return 1;
        }

        return $token->is([')', ']', '}']) ? -1 : 0;
    }

    public static function parseError(string $code): ?\ParseError
    {
        try {
            @\PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            return $e;
        }

        return null;
    }
}
