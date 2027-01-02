<?php
namespace Mortise\Http;

final class Request
{
    /** @param array<string, string> $headers lower-cased names */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        private readonly string $ip = '',
    ) {}

    /**
     * The address the request came from, '' while building. Behind a proxy or CDN this is the
     * proxy's: what a header claims is not believed, since a visitor can write it.
     */
    public function ip(): string
    {
        return $this->ip;
    }

    /** A posted field as text. A visitor can send an array under any name; that reads as ''. */
    public function input(string $name): string
    {
        return is_string($this->post[$name] ?? null) ? $this->post[$name] : '';
    }

    /** The same request with one posted field less. */
    public function without(string $name): self
    {
        return new self($this->method, $this->path, $this->query, array_diff_key($this->post, [$name => 0]), $this->headers, $this->ip);
    }

    /** A query parameter as text. */
    public function param(string $name): string
    {
        return is_string($this->query[$name] ?? null) ? $this->query[$name] : '';
    }

    public static function fromGlobals(array $server, array $query, array $post): self
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(strtr(substr($key, 5), '_', '-'))] = (string) $value;
            }
        }

        // Not parse_url(): it reads "//a/b" as a host.
        return new self($server['REQUEST_METHOD'], explode('?', $server['REQUEST_URI'], 2)[0], $query, $post, $headers, $server['REMOTE_ADDR'] ?? '');
    }
}
