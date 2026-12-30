<?php
namespace Mortise\Compiler;

use Mortise\Code;
use Mortise\CompileError;

final class ServerBlock
{
    private const RESERVED = ['this', 'client', 'slot', 'errors', 'old', 'render'];

    /** @var list<Declaration> */
    public array $props = [];
    /** @var list<Declaration> */
    public array $state = [];
    /** @var list<Method> */
    public array $methods = [];
    public ?string $layout = null;
    public bool $dynamic = false;

    /** @var list<\PhpToken> significant tokens only */
    private array $tokens = [];
    /** @var list<int> where each significant token sits in $all */
    private array $positions = [];
    /** @var list<\PhpToken> */
    private array $all;
    private int $i = 0;

    private function __construct(string $src, private readonly int $line, private readonly string $file)
    {
        $this->all = array_slice(@\PhpToken::tokenize('<?php ' . $src), 1);
        foreach ($this->all as $index => $token) {
            if ($reason = Php::superglobal($token)) {
                $this->fail(Code::Superglobal, $token, $reason);
            }
            if ($token->is(T_CLOSE_TAG)) {
                $this->fail(Code::ServerSyntax, $token, '?> is not allowed');
            }
            if (!$token->isIgnorable()) {
                $this->tokens[] = $token;
                $this->positions[] = $index;
            }
        }
    }

    public static function parse(string $src, int $line, string $file): self
    {
        $block = new self($src, $line, $file);
        $block->read();

        return $block;
    }

    private function read(): void
    {
        $names = $methods = [];
        while ($this->i < count($this->tokens)) {
            $token = $this->next();
            if ($token->text === 'prop' || $token->text === 'state') {
                $declaration = $this->declaration($token);
                $this->claim($names, $declaration->name, $token);
                $this->{$token->text === 'prop' ? 'props' : 'state'}[] = $declaration;
            } elseif ($token->text === 'layout') {
                $this->layout($token);
            } elseif ($token->text === 'dynamic') {
                $this->dynamic = true;
                $this->expect(';');
            } elseif ($token->is([T_FUNCTION, T_STATIC])) {
                $method = $this->method($token);
                $this->claim($methods, $method->name, $token);
                $this->methods[] = $method;
            } else {
                $this->fail(Code::ServerSyntax, $token, "Unexpected '{$token->text}' in <server>");
            }
        }
    }

    private function layout(\PhpToken $keyword): void
    {
        if ($this->layout !== null) {
            $this->fail(Code::ReservedName, $keyword, 'layout is already set');
        }
        $from = $this->i;
        while ($this->next()->text !== ';') {
        }
        $name = $this->i - 1 > $from ? $this->source($from, $this->i - 1) : '';
        if (!preg_match('/^[\w-]+$/', $name)) {
            $this->fail(Code::ServerSyntax, $keyword, 'Write layout name;');
        }
        $this->layout = $name;
    }

    /** @param array<string, true> $seen */
    private function claim(array &$seen, string $name, \PhpToken $at): void
    {
        $key = strtolower($name);
        if (isset($seen[$key]) || in_array($key, self::RESERVED, true) || str_starts_with($name, '__')) {
            $this->fail(Code::ReservedName, $at, "'$name' is reserved or already used");
        }
        $seen[$key] = true;
    }

    private function declaration(\PhpToken $keyword): Declaration
    {
        $from = $this->i;
        while (!($token = $this->next())->is(T_VARIABLE)) {
        }
        $type = $this->i - 1 > $from ? $this->source($from, $this->i - 1) : '';
        $name = '\\\\?[A-Za-z_][\w\\\\]*';
        if (!preg_match("/^\\??$name(?:[|&]$name)*$/", $type)) {
            $this->fail(Code::ServerSyntax, $keyword, "{$keyword->text} {$token->text} needs a type");
        }
        $parts = preg_split('/[|&]/', strtolower(ltrim($type, '?')));
        if (array_intersect($parts, ['callable', 'void', 'never', 'static'])
            || count($parts) !== count(array_unique($parts))
            || ($type[0] === '?' && (count($parts) > 1 || in_array($parts[0], ['mixed', 'null'], true)))
            || (count($parts) > 1 && in_array('mixed', $parts, true))) {
            $this->fail(Code::ServerSyntax, $keyword, "PHP does not allow a property of type $type");
        }
        $name = substr($token->text, 1);
        $next = $this->next();
        $default = null;
        if ($next->text === '=') {
            $default = $this->defaultValue($keyword);
        } elseif ($next->text !== ';') {
            $this->fail(Code::ServerSyntax, $next, "Expected ';' after \$$name");
        }

        return new Declaration($name, $type, $default, $this->lineOf($keyword));
    }

    private function defaultValue(\PhpToken $keyword): string
    {
        $from = $this->i;
        $depth = 0;
        while (($token = $this->next())->text !== ';' || $depth > 0) {
            $depth += Php::depth($token);
            if ($depth < 0) {
                $this->fail(Code::ServerSyntax, $token, 'Unbalanced default value');
            }
        }
        $value = $this->source($from, $this->i - 1);
        if (Php::parseError("<?php ($value);")) {
            $this->fail(Code::ServerSyntax, $keyword, 'Invalid default value');
        }

        return trim($value);
    }

    private function method(\PhpToken $first): Method
    {
        $static = $first->is(T_STATIC);
        if ($static) {
            $this->expect('function');
        }
        $name = $this->next();
        if (!preg_match('/^[a-zA-Z_]\w*$/', $name->text)) {
            $this->fail(Code::ServerSyntax, $first, 'A function needs a name');
        }
        $start = $this->i - ($static ? 3 : 2);
        $depth = 0;
        $opened = false;
        do {
            $token = $this->next();
            $depth += Php::depth($token);
            // A ';' before the body, or a stray closer, would run into the next declaration.
            if ($depth < 0 || (!$opened && $depth === 0 && $token->text === ';')) {
                $this->fail(Code::ServerSyntax, $token, "Function {$name->text} needs a { body }");
            }
            $opened = $opened || ($token->text === '{' && $depth === 1);
        } while (!$opened || $depth > 0);

        $code = $this->source($start, $this->i);

        $error = Php::parseError('<?php class _ {' . str_repeat("\n", $first->line - 1) . $code . '}');
        if ($error) {
            throw CompileError::at(Code::ServerSyntax, $this->file, $this->line + $error->getLine() - 1, $error->getMessage());
        }

        return new Method($name->text, $static, $code, $this->lineOf($first));
    }

    /** Source text from significant token $from up to, not including, $to. */
    private function source(int $from, int $to): string
    {
        $start = $this->positions[$from];
        $length = $this->positions[$to - 1] - $start + 1;

        return implode('', array_column(array_slice($this->all, $start, $length), 'text'));
    }

    private function next(): \PhpToken
    {
        if (!isset($this->tokens[$this->i])) {
            $this->fail(Code::ServerSyntax, end($this->tokens) ?: $this->all[0], '<server> ends too early');
        }

        return $this->tokens[$this->i++];
    }

    private function expect(string $text): void
    {
        $token = $this->next();
        if ($token->text !== $text) {
            $this->fail(Code::ServerSyntax, $token, "Expected '$text'");
        }
    }

    private function lineOf(\PhpToken $token): int
    {
        return $this->line + $token->line - 1;
    }

    private function fail(Code $code, \PhpToken $at, string $message): never
    {
        throw CompileError::at($code, $this->file, $this->lineOf($at), $message);
    }
}
