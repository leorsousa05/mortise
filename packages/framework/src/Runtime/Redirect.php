<?php
namespace Mortise\Runtime;

final class Redirect extends Signal
{
    public function __construct(public readonly string $url)
    {
        parent::__construct("Redirect to $url");
    }
}
