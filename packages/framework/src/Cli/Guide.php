<?php
namespace Mortise\Cli;

/** "mortise guide <topic>": one part of the reference, so that an agent need not read all of it. */
final class Guide
{
    private const AI = __DIR__ . '/../../ai';

    /** @return array<string, string> topic to text: "live" is all of LIVE.md, then one for each heading */
    private static function all(): array
    {
        $topics = ['live' => file_get_contents(self::AI . '/LIVE.md')];
        foreach (['LANGUAGE.md', 'LIVE.md'] as $file) {
            foreach (preg_split('/^(?=## )/m', str_replace("\r\n", "\n", file_get_contents(self::AI . "/$file"))) as $section) {
                if (preg_match('/^## (.+)$/m', $section, $m)) {
                    $name = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($m[1])), '-');
                    $topics[$file === 'LIVE.md' ? "live-$name" : $name] = $section;
                }
            }
        }

        return $topics;
    }

    /** @return list<string> */
    public static function topics(): array
    {
        return array_keys(self::all());
    }

    public static function topic(string $name): string
    {
        return self::all()[$name] ?? throw new \InvalidArgumentException("There is no topic '$name'. Topics: " . implode(', ', self::topics()));
    }
}
