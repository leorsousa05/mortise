<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\DevServer;
use Mortise\Http\Request;

/** An agent fixes what an error says: it must name the right place, all of them, and what to do. */
final class ExactErrorsTest extends SiteTestCase
{
    private const HEAD_FN = "function head(Head \$head): void { \$head->title('P'); \$head->description('P page.'); }\n";

    /** @return list<array{string, string, int}> code, file, line */
    private function found(): array
    {
        return array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->check());
    }

    private function errors(): array
    {
        return array_values(array_filter($this->found(), fn (array $d) => $d[0][0] === 'E'));
    }

    private function page(string $server, string $markup = '<p>x</p>', string $name = 'p'): void
    {
        $this->write(["src/pages/$name.mor" => "<Server>\n$server" . self::HEAD_FN . "</Server>\n$markup\n"]);
    }

    public function testEveryMistakeInAFileIsReportedAtOnce(): void
    {
        $this->page('', "<p>{\$a}</p>\n<p>{\$b}</p>\n<Nope />\n{#each [1] as \$n}<p>{\$n}{\$c}</p>{/each}");
        $this->assertSame([
            ['E013', 'src/pages/p.mor', 4], ['E013', 'src/pages/p.mor', 5], ['E011', 'src/pages/p.mor', 6], ['E013', 'src/pages/p.mor', 7],
        ], $this->errors());
    }

    public function testAFileThatFailsDoesNotHideAnother(): void
    {
        $this->page('', '<p>{$a}</p>', 'p');
        $this->page("function load(): void { nope(); }\n", '<p>x</p>', 'q');
        $this->assertSame([['E013', 'src/pages/p.mor', 4], ['E023', 'src/pages/q.mor', 2]], $this->errors());
    }

    public function testAnErrorInAppNamesTheAppFile(): void
    {
        $this->write(['src/app/Sums.php' => "<?php\nfinal class Sums\n{\n    public static function all(): int\n    {\n        return intdiv(1, 0);\n    }\n}\n"]);
        $this->page("function load(): void { \\Sums::all(); }\n");
        $problems = (new Builder($this->root))->check();
        $this->assertSame(['E032', 'src/app/Sums.php', 6], [$problems[0]->code, $problems[0]->file, $problems[0]->line]);
        $this->assertStringContainsString('src/pages/p.mor:2', $problems[0]->message);
    }

    public function testABadLayoutPropNamesThePage(): void
    {
        $this->page("function layoutProps(): array { return ['titel' => 'x']; }\n");
        [$problem] = array_values(array_filter((new Builder($this->root))->check(), fn ($d) => $d->code[0] === 'E'));
        $this->assertSame(['src/pages/p.mor', 2], [$problem->file, $problem->line]);
        $this->assertStringContainsString('src/layouts/main.mor', $problem->message);
    }

    public function testAMissingValueSaysWhatToDo(): void
    {
        $this->page("state array \$a = [];\nfunction load(): void { \$x = \$this->a['nope']; }\n");
        [$problem] = array_values(array_filter((new Builder($this->root))->check(), fn ($d) => $d->code[0] === 'E'));
        $this->assertSame('E032', $problem->code);
        $this->assertStringContainsString('notFound()', $problem->fix);
    }

    public function testDevNamesTheSourceLine(): void
    {
        $this->write(['src/pages/p.mor' => "<Server>\ndynamic;\nfunction load(): void {\n    intdiv(1, 0);\n}\n</Server>\n<p>x</p>"]);
        $response = (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle(new Request('GET', '/p', headers: ['host' => '127.0.0.1:8000']));
        $this->assertSame(500, $response->status);
        $this->assertStringContainsString('src/pages/p.mor:4', $response->body);
    }

    public function testDevNamesThePageForABadLayoutProp(): void
    {
        $this->write(['src/pages/p.mor' => "<Server>\nfunction layoutProps(): array { return ['titel' => 'x']; }\n" . self::HEAD_FN . "</Server>\n<p>x</p>"]);
        $response = (new DevServer($this->root, 'http://127.0.0.1:8000'))->handle(new Request('GET', '/p', headers: ['host' => '127.0.0.1:8000']));
        $this->assertStringContainsString('src/pages/p.mor:2', $response->body);
    }

    public function testValidCssAndMarkupThatLookWrongPass(): void
    {
        $css = "a { background: url(\n//cdn.example/i.png); content: \"x; // y\"; }\nb { background: url(data:text/plain;//abc); }\n.a\\ body, .w\\>body { color: red; }";
        $this->page('', "<p title=\"first\n<client only>\">x</p>\n<style>\n$css\n</style>");
        $this->assertSame([], $this->errors());
    }

    public function testAttributesOnABlockTagAreExplained(): void
    {
        $this->page('', "<p>x</p>\n<style scoped>\np { color: red; }\n</style>");
        [$problem] = (new Builder($this->root))->check();
        $this->assertSame(['E014', 'src/pages/p.mor', 5], [$problem->code, $problem->file, $problem->line]);
        $this->assertStringContainsString('attributes', $problem->message);
    }

    public function testCssThatWouldDoNothingIsReported(): void
    {
        $this->page('', "<p>x</p>\n<style>\np { color: red; }\n// a note\nem { color: red; }\n</style>");
        [$problem] = (new Builder($this->root))->check();
        $this->assertSame(['src/pages/p.mor', 7], [$problem->file, $problem->line]);
        $this->assertStringContainsString('/* */', $problem->message);

        foreach (['body { margin: 0; }', ':root { --a: 1; }', 'p, html:hover { color: red; }'] as $css) {
            $this->page('', "<p>x</p>\n<style>\n$css\n</style>");
            $this->assertStringContainsString('layout', (new Builder($this->root))->check()[0]->message, $css);
        }
    }

    public function testCssThatWorksIsLeftAlone(): void
    {
        $this->page('', "<p class=\"a\">x</p>\n<style>\n/* // */\nhtml.dark .a, body > .a { background: url(//x.example/i.png); }\n.body { color: red; }\n</style>");
        $this->write(['src/layouts/main.mor' => "<html lang=\"en\"><head></head><body><slot /></body></html>\n<style>\nbody { margin: 0; }\n:root { --a: 1; }\n</style>\n"]);
        $this->assertSame([], $this->errors());
    }
}
