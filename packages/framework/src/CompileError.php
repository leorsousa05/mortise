<?php
namespace Mortise;

final class CompileError extends \RuntimeException
{
    /** @var list<Diagnostic> every mistake found, the first one included */
    public readonly array $diagnostics;

    private function __construct(public readonly Diagnostic $diagnostic, array $rest = [])
    {
        $this->diagnostics = [$diagnostic, ...$rest];
        parent::__construct("{$diagnostic->file}:{$diagnostic->line}: {$diagnostic->message}");
    }

    /** @param non-empty-list<Diagnostic> $diagnostics */
    public static function all(array $diagnostics): self
    {
        return new self($diagnostics[0], array_slice($diagnostics, 1));
    }

    public static function at(Code $code, string $file, int $line, string $message): self
    {
        return new self(new Diagnostic($code->value, $file, $line, $message, $code->fix()));
    }
}
