<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;

/** An agent stops when check says nothing, so what would break later has to be said here. */
final class CleanMeansWorksTest extends SiteTestCase
{
    private const SUBMIT = "function submit(Request \$request)\n{\n    %s\n    redirect('/');\n}\n";

    /** @return list<array{string, string, int}> code, file, line */
    private function problems(): array
    {
        return array_map(static fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->check());
    }

    private function page(string $server, string $markup = 'x'): void
    {
        $this->write(['src/pages/p.mor' => "<Server>\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n$server</Server>\n$markup\n"]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function broken(): iterable
    {
        yield 'a missing $' => ['', '{#if false}{title}{/if}'];
        yield 'a dot for a property' => ['state array $u = [];' . "\n", '{#if false}{$u.name}{/if}'];
        yield 'an unknown property' => ['', '{#if false}{$this->nope}{/if}'];
        yield 'an unknown method' => ['', '{#if false}{$this->nofn()}{/if}'];
        yield 'an unknown class in submit' => [sprintf(self::SUBMIT, "Mailer::send('a');"), 'x'];
        yield 'a new unknown class' => [sprintf(self::SUBMIT, "new Mailer();"), 'x'];
        yield 'an unknown static method' => [sprintf(self::SUBMIT, "\\DateTime::nope();"), 'x'];
        yield 'a misspelled request method' => [sprintf(self::SUBMIT, "\$request->inptu('a');"), 'x'];
        yield 'a misspelled head method' => ['', 'x<!-- -->' . "\n" . '{#if false}{request()->inptu("a")}{/if}'];
    }

    /** @dataProvider broken */
    #[\PHPUnit\Framework\Attributes\DataProvider('broken')]
    public function testCodeThatNeverRanIsStillChecked(string $server, string $markup): void
    {
        $this->page($server, $markup);
        $problems = $this->problems();
        $this->assertNotSame([], $problems);
        $this->assertSame('src/pages/p.mor', $problems[0][1]);
    }

    public function testCorrectCodeIsNotReported(): void
    {
        $this->write(['src/app/Orders.php' => '<?php final class Orders { public const LIMIT = 3; public static function save(string $a): void {} public function all(): array { return []; } }']);
        $this->page(
            "state array \$items = [];\nstate int \$count = 0;\n"
            . "function load(): void { \$this->items = array_map(fn (string \$a): string => \$a, []); \$this->count = \$this->total(); try { new \\DateTime(); } catch (\\Exception|\\Error \$e) {} }\n"
            . "function total(): int { return \\Orders::LIMIT + count((new Orders())->all()) + PHP_INT_SIZE + strlen(str_pad('a', 2, ' ', STR_PAD_LEFT)); }\n"
            . sprintf(self::SUBMIT, "Orders::save(\$request->input('a')); if (\$request instanceof Request) { invalid([], status: 429); }"),
            '{#each $items as $item}{$item}{/each}{$this->count}{#if false}{$this->total()}{Orders::LIMIT}{true ? null : false}{/if}'
        );
        $this->assertSame([], $this->problems());
    }

    /** @return iterable<string, array{string, string}> valid PHP that only looks wrong */
    public static function valid(): iterable
    {
        $load = "function load(): void { %s }\n";
        yield 'a key inside a string' => [sprintf($load, "\$u = ['name' => 1]; \$a = \"Hi \$u[name]\"; \$b = <<<T\nHi \$u[name] {\$u['name']}\nT;\n"), 'x'];
        yield 'an anonymous class' => [sprintf($load, '$o = new class extends \\ArrayObject implements \\Countable, \\Stringable { use \\SharedBits; private int $v = 1; const int X = 2; function __toString(): string { return (string) $this->v; } };'), 'x'];
        yield 'an intersection return' => ["function all(): \\Countable&\\ArrayAccess { return new \\ArrayObject(); }\n" . sprintf($load, '$this->all(); $f = fn (): (\\Countable&\\ArrayAccess)|null => null;'), 'x'];
        yield 'an attribute' => ["function hide(#[SensitiveParameter] string \$s): void {}\n" . sprintf($load, "\$this->hide('a');"), 'x'];
        yield 'the same name for another type' => [sprintf(self::SUBMIT, "\$request->input('a');") . "function count(\$request): int { return \$request->count(); }\n" . sprintf($load, '$this->count(new \\ArrayObject());'), 'x'];
        yield 'another object with request()' => [sprintf($load, '$c = new class { function request(): static { return $this; } function send(): void {} }; $c->request()->send();'), 'x'];
        yield 'a guarded extension' => [sprintf($load, "if (extension_loaded('nope')) { new \\Nope\\Client(); }"), 'x'];
        yield 'a method called by a built name' => ["function fmtA(): void {}\n" . sprintf($load, "\$this->{'fmt' . 'A'}();"), 'x'];
    }

    /** @dataProvider valid */
    #[\PHPUnit\Framework\Attributes\DataProvider('valid')]
    public function testValidCodeIsLeftAlone(string $server, string $markup): void
    {
        $this->write(['src/app/SharedBits.php' => '<?php trait SharedBits {}']);
        $this->page($server, $markup);
        $this->assertSame([], $this->problems());
    }

    public function testALayoutWithoutASlotLosesThePage(): void
    {
        $this->write(['src/layouts/main.mor' => '<!doctype html><html lang="en"><head></head><body><a href="/">home</a></body></html>']);
        $this->assertSame([['E030', 'src/layouts/main.mor', 1]], $this->problems());
    }

    public function testAFunctionNothingCallsIsAMisspelling(): void
    {
        $this->page("function laod(): void {}\n");
        $this->assertSame([['E031', 'src/pages/p.mor', 3]], $this->problems());
    }

    public function testAPageHookInAComponentNeverRuns(): void
    {
        $this->write(['src/components/Card.mor' => "<Server>\nfunction submit() {}\n</Server>\n<p>c</p>"]);
        $this->assertSame([['E031', 'src/components/Card.mor', 2]], $this->problems());
    }

    public function testBrokenBrowserCodeIsFound(): void
    {
        if (trim((string) shell_exec('node --version')) === '') {
            $this->markTestSkipped('node is not installed');
        }
        $this->write(['src/components/Bad.mor' => "<div></div>\n<Client>\nexport function mount(el { nonsense ((\n</Client>\n"]);
        $this->assertSame([['E015', 'src/components/Bad.mor', 3]], $this->problems());
    }

    public function testASlotInACommentIsNotASlot(): void
    {
        $this->write([
            'src/components/Box.mor' => '<div><!-- <slot /> --><!--
                <slot name="head" />
            --></div>',
            'src/pages/p.mor' => self::HEAD . '<Box>lost</Box>',
        ]);
        $this->assertSame([['E012', 'src/pages/p.mor', 4]], $this->problems());
    }

    public function testTwoLayoutsCannotShareAName(): void
    {
        $this->write(['src/layouts/old/main.mor' => '<!doctype html><html lang="en"><head></head><body><slot /></body></html>']);
        $this->assertSame([['E005', 'src/layouts/old/main.mor', 1]], $this->problems());
    }
}
