<?php
namespace Mortise\Compiler;

/** A prop or state line. `default` is PHP source, null when there is none. */
final class Declaration
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $default,
        public readonly int $line,
    ) {}
}
