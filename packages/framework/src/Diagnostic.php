<?php
namespace Mortise;

final class Diagnostic
{
    public function __construct(
        public readonly string $code,
        public readonly string $file,
        public readonly int $line,
        public readonly string $message,
        public readonly string $fix,
    ) {}
}
