<?php
namespace Mortise\Runtime;

/** Structured data: what a helper takes, checked, and what a hand-written entry holds. */
final class Schema
{
    /** @return list<array> the entry itself, or a list's entries, plus what is in "@graph" */
    public static function nodes(array $data): array
    {
        $nodes = [];
        foreach (array_is_list($data) ? $data : [$data] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodes[] = $node;
            if (is_array($node['@graph'] ?? null)) {
                array_push($nodes, ...self::nodes($node['@graph']));
            }
        }

        return $nodes;
    }

    /** @return list<array{string, string}> name and path of each step */
    public static function trail(mixed $trail): array
    {
        $steps = [];
        foreach (is_array($trail) && !array_is_list($trail) ? $trail : [] as $name => $path) {
            // PHP turns the key "2024" into an int.
            $name = trim((string) $name);
            if ($name === '' || !is_string($path) || !preg_match('~^/(?![/\\\\])[^?#]*$~', $path)) {
                $steps = [];
                break;
            }
            $steps[] = [$name, $path];
        }

        return $steps ?: throw new BadFact("breadcrumbs() takes [name => path], such as ['Home' => '/', 'Blog' => '/blog']");
    }
}
