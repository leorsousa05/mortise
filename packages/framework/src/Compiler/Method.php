<?php
namespace Mortise\Compiler;

final class Method
{
    public function __construct(
        public readonly string $name,
        public readonly bool $static,
        public readonly string $code,
        public readonly int $line,
    ) {}
}
