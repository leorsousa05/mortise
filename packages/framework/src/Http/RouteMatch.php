<?php
namespace Mortise\Http;

final class RouteMatch
{
    /** @param array<string, string> $params */
    public function __construct(
        public readonly mixed $value,
        public readonly array $params = [],
        public readonly ?string $redirect = null,
    ) {}
}
