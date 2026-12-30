<?php
namespace Mortise;

final class CompileError extends \RuntimeException
{
    private function __construct(public readonly Diagnostic $diagnostic)
    {
        parent::__construct("{$diagnostic->file}:{$diagnostic->line}: {$diagnostic->message}");
    }

    public static function at(Code $code, string $file, int $line, string $message): self
    {
        return new self(new Diagnostic($code->value, $file, $line, $message, $code->fix()));
    }
}
