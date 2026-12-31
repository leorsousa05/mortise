<?php
namespace Mortise\Runtime;

final class Invalid extends Signal
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors, public readonly int $status = 422)
    {
        if ($status < 400 || $status > 499) {
            throw new \InvalidArgumentException("invalid() takes a status from 400 to 499, such as 429; got $status");
        }
        parent::__construct('Invalid form');
    }
}
