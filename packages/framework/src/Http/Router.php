<?php
namespace Mortise\Http;

/** The path of a page file is its URL; [name] stands for one segment. */
final class Router
{
    /** Letters, numbers, "_" and "-": nothing that can walk the file system. */
    private const SEGMENT = '/^[\p{L}\p{M}\p{N}_-]+$/Du';
    private const PARAMETER = '/^\[([A-Za-z_]\w*)\]$/D';

    /** @var array<string, array{list<string>, mixed}> segments and value, by shape */
    private array $routes = [];

    public static function pattern(string $file): string
    {
        $path = preg_replace('~(^|/)index$~', '', preg_replace('/\.mor$/', '', $file));

        return '/' . $path;
    }

    public function add(string $pattern, mixed $value): void
    {
        $segments = $pattern === '/' ? [] : explode('/', substr($pattern, 1));
        $names = [];
        foreach ($segments as $segment) {
            if (!preg_match(self::PARAMETER, $segment, $m)) {
                if (strpbrk($segment, '[]') !== false) {
                    throw new \InvalidArgumentException("Broken parameter in $pattern; write [name]");
                }
            } elseif (isset($names[$m[1]])) {
                throw new \InvalidArgumentException("Parameter [$m[1]] is repeated in $pattern");
            } else {
                $names[$m[1]] = true;
            }
        }
        // "blog/[slug]" and "blog/[id]" answer the same URLs.
        $shape = implode('/', array_map(fn ($s) => str_starts_with($s, '[') ? '[]' : $s, $segments));
        if (isset($this->routes[$shape])) {
            throw new \InvalidArgumentException("Two pages answer $pattern");
        }
        $this->routes[$shape] = [$segments, $value];
    }

    public function match(string $path): ?RouteMatch
    {
        if (!str_starts_with($path, '/')) {
            return null;
        }
        $trimmed = $path === '/' ? $path : rtrim($path, '/');
        $segments = $trimmed === '/' ? [] : array_map(rawurldecode(...), explode('/', substr($trimmed, 1)));
        // Also refuses empty segments, so a redirect can never start with "//" and leave the site.
        foreach ($segments as $segment) {
            if (!preg_match(self::SEGMENT, $segment)) {
                return null;
            }
        }

        $best = null;
        $bestRank = null;
        foreach ($this->routes as [$pattern, $value]) {
            if (count($pattern) !== count($segments)) {
                continue;
            }
            $params = [];
            $rank = '';
            foreach ($pattern as $i => $part) {
                if (preg_match(self::PARAMETER, $part, $m)) {
                    $params[$m[1]] = $segments[$i];
                    $rank .= '1';
                } elseif ($part === $segments[$i]) {
                    $rank .= '0';
                } else {
                    continue 2;
                }
            }
            // A fixed segment beats a parameter, judged from the left.
            if ($bestRank === null || strcmp($rank, $bestRank) < 0) {
                [$best, $bestRank] = [new RouteMatch($value, $params), $rank];
            }
        }

        if ($best !== null && $trimmed !== $path) {
            return new RouteMatch($best->value, $best->params, $trimmed === '' ? '/' : $trimmed);
        }

        return $best;
    }
}
