<?php
namespace Mortise\Runtime;

final class Invalid extends Signal
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Invalid form');
    }
}
