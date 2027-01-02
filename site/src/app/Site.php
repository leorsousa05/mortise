<?php
/** What the page shows about itself: its own sources, so they cannot go stale. */
final class Site
{
    /** Colours a piece of .mor code. Every part is escaped, so the result is safe to print as HTML. */
    public static function highlight(string $code): string
    {
        $html = '';
        // Keywords only count inside <Server> and <Client>; in markup they are ordinary words.
        foreach (preg_split('~(<(?:Server|Client)>.*?</(?:Server|Client)>)~s', $code, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$code] as $i => $part) {
            $words = $i % 2 ? '|(?<k>\b(?:as|async|await|catch|class|const|else|export|for|foreach|function|if|let|new|of|prop|public|return|state|static|string|try)\b)' : '';
            $pattern = '~(?<c><!--.*?-->|/\*.*?\*/|(?<![:\\\\])//[^\n]*)'
                . '|(?<s>(?<![A-Za-z])(?:"[^"\n]*"|\'[^\'\n]*\'|`[^`]*`))'
                . '|(?<t></?[A-Za-z][\w-]*|(?<![-=])/?>|\{[#/@:]\w+)'
                . '|(?<v>\$\w+)|(?<n>\b\d+\b)' . $words . '~s';
            $at = 0;
            preg_match_all($pattern, $part, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                foreach (['c', 's', 't', 'v', 'n', 'k'] as $kind) {
                    [$text, $from] = $match[$kind] ?? ['', -1];
                    if ($from >= 0 && $text !== '') {
                        $html .= htmlspecialchars(substr($part, $at, $from - $at)) . "<span class=\"$kind\">" . htmlspecialchars($text) . '</span>';
                        $at = $from + strlen($text);
                        break;
                    }
                }
            }
            $html .= htmlspecialchars(substr($part, $at));
        }

        return $html;
    }

    /** $files is one name, or several joined with " + ". */
    public static function source(string $files): string
    {
        $all = array_map(static fn (string $file) => file_get_contents(dirname(__DIR__) . "/components/$file"), explode(' + ', $files));
        return implode("\n", $all);
    }

    /** Measured by packages/framework/bench/compare.sh: name, KB of JavaScript (gzip), packages installed, MB on disk. */
    public const MEASURED = [
        ['Mortise 0.2.0', 0, 1, 1, 'mortise'],
        ['Astro 7.5.5', 0, 196, 192, 'astro'],
        ['SvelteKit 3.7.0', 32, 43, 51, 'svelte'],
        ['Nuxt 4.7.1', 41, 451, 217, 'nuxt'],
        ['Next.js 16.5.3', 136, 26, 369, 'nextdotjs'],
    ];

    /**
     * The three visible faces of one block in the chart, as SVG points. $max is the tallest, 260 high.
     *
     * @return array{front: string, side: string, top: string, label: int}
     */
    public static function tower(int $place, int $value, int $max): array
    {
        $left = 20 + $place * 150;
        $right = $left + 90;
        $top = 320 - max($value ? 16 : 3, (int) round($value * 260 / $max));
        return [
            'front' => "$left,$top $right,$top $right,320 $left,320",
            'side' => "$right,$top " . ($right + 30) . ',' . ($top - 18) . ' ' . ($right + 30) . ",302 $right,320",
            'top' => "$left,$top " . ($left + 30) . ',' . ($top - 18) . ' ' . ($right + 30) . ',' . ($top - 18) . " $right,$top",
            'label' => $top - 32,
        ];
    }

    /** From each project's own documentation, read on 31 December 2026: name, docs, language, Node.js, static files, when to pick it. */
    public const OTHERS = [
        ['Laravel with Livewire', 'https://laravel.com/docs/vite', 'PHP', 'Yes with Vite, 16 or newer', 'Not in the pages we read', 'You are building an application with a database and accounts, without leaving PHP.', 'laravel'],
        ['Symfony with UX', 'https://symfony.com/doc/current/frontend.html', 'PHP', 'No with AssetMapper', 'Not in the page we read', 'You have a large application and want mature, separate parts.', 'symfony'],
        ['Next.js', 'https://nextjs.org/docs/app/guides/static-exports', 'JavaScript, React', 'Yes, 20.9 or newer', 'Yes, output: export', 'Your team writes React and needs its libraries.', 'nextdotjs'],
        ['Astro', 'https://docs.astro.build/en/concepts/islands/', 'JavaScript', 'Yes, 22 or newer', 'Yes, by default', 'Content sites that want islands written in React, Vue or Svelte.', 'astro'],
        ['SvelteKit', 'https://svelte.dev/docs/kit/adapter-static', 'JavaScript, Svelte', 'Yes', 'Yes, adapter-static', 'Your pages behave like an app and you like Svelte.', 'svelte'],
        ['Nuxt', 'https://nuxt.com/docs/4.x/getting-started/deployment', 'JavaScript, Vue', 'Yes, 22 or newer', 'Yes, nuxt generate', 'Your team writes Vue.', 'nuxt'],
    ];

    /** Messages copied from "mortise check --json" on a starter site with each mistake added. */
    public const MISTAKES = [
        'A picture without alt text' => ['<img src="/site.css">', 'E019', 'An <img> has no alt: /site.css', 'Add alt="..." saying what the picture shows, or alt="" if it is decoration.'],
        'A link to a page that is not there' => ['<a href="/menu">Menu</a>', 'E020', "'/menu' is neither a page nor a file in public/", 'Point it at a page or at a file in public/.'],
        'A variable nobody declared' => ['<p>{$price}</p>', 'E013', 'Unknown variable $price', 'Declare it as a prop or state in <Server>, or fix the spelling.'],
        'A component that does not exist' => ['<Card />', 'E011', 'Unknown component <Card>', 'Create src/components/<Name>.mor, or use a lower-case HTML tag.'],
        'Reading visitor input the unsafe way' => ['<p>{$_GET["q"]}</p>', 'E004', '$_GET is not allowed', 'Use request() instead of PHP superglobals.'],
    ];
}
