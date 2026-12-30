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
