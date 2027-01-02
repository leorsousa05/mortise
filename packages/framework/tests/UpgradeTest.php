<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\Files;
use Mortise\Build\OwnPaths;
use Mortise\Cli\TestRunner;
use Mortise\Cli\Upgrade;
use PHPUnit\Framework\Attributes\DataProvider;

/** A 0.9 project is moved into the new layout and nothing of the owner's is lost. */
final class UpgradeTest extends SiteTestCase
{
    private const AGENTS = "Read `LANGUAGE.md` and @LIVE.md, then `skills/mortise-website/SKILL.md`.\r\nPut classes in app/, scripts in `client/`; import `client/money.js`. Edit pages/index.mor, not `.mortise-cache/`.\r\n";

    private const BOOK = "<?php\nfinal class Bookings\n{\n    public static function add(string \$line): void\n    {\n        \$folder = __DIR__ . '/../storage';\n        is_dir(\$folder) || mkdir(\$folder, 0700, true);\n        file_put_contents(\"\$folder/b.jsonl\", \"\$line\\n\", FILE_APPEND);\n    }\n}\n";

    protected function setUp(): void
    {
        parent::setUp();
        Files::delete("{$this->root}/src");
        Files::delete("{$this->root}/layouts");
        $this->write([
            'pages/index.mor' => self::HEAD . '<Card /><form method="post" action="/book"><button>go</button></form>',
            'pages/book.mor' => "<Server>dynamic;\nfunction submit(Request \$r) { Bookings::add('x'); redirect('/'); }\nfunction head(Head \$head): void { \$head->title('B'); \$head->description('B'); }</Server>\n<p>b</p>",
            'components/Card.mor' => '<p>card</p>',
            'layouts/main.mor' => '<!doctype html><html lang="en"><head></head><body><a href="/">home</a><slot /></body></html>',
            'app/Bookings.php' => self::BOOK,
            'client/money.js' => "export const a = 1;\n",
            'tests/none.txt' => 'kept',
            'storage/kept.txt' => 'kept',
            'AGENTS.md' => self::AGENTS,
            'CLAUDE.md' => "@AGENTS.md\n",
            '.gitignore' => "vendor/\n.mortise-cache/\napp/secrets.php\n/pages/drafts/\nstorage/\n",
            'LANGUAGE.md' => "# Mortise: the language\nold\n",
            'LIVE.md' => "# Live components\nold\n",
            'skills/mortise-website/SKILL.md' => 'old',
            'skills/mortise-website/notes.md' => 'mine',
            'skills/mortise-website/references/looks.md' => 'shipped by 0.9.1',
            'skills/mine/SKILL.md' => 'mine',
            '.mortise-cache/lock' => '',
        ]);
    }

    private function tree(): array
    {
        return array_map(file_get_contents(...), array_diff_key(Files::all($this->root), ["run.php" => 0]));
    }

    private function upgrade(?\Closure $move = null): array
    {
        $upgrade = new Upgrade($this->root, $move);

        return $upgrade->apply($upgrade->plan());
    }

    private function read(string $file): string
    {
        return file_get_contents("{$this->root}/$file");
    }

    public function testMovesAnOldProject(): void
    {
        $kept = fn () => array_filter($this->tree(), fn ($name) => preg_match('~^(storage|config|public|tests)/~', $name), ARRAY_FILTER_USE_KEY);
        $before = $kept();
        $this->upgrade();
        foreach (['app/Bookings.php', 'client/money.js', 'components/Card.mor', 'layouts/main.mor', 'pages/index.mor'] as $file) {
            $this->assertFileExists("{$this->root}/src/$file");
            $this->assertFileDoesNotExist("{$this->root}/$file");
        }
        $this->assertSame($before, $kept());
    }

    public function testDryRunChangesNothing(): void
    {
        $before = $this->tree();
        [$code, $out] = $this->command('upgrade', '--dry-run');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('src/pages', $out);
        $this->assertSame($before, $this->tree());
    }

    public function testStopsWhenADestinationExists(): void
    {
        $this->write(['src/app/x.php' => '<?php']);
        $before = $this->tree();
        [$code, , $errors] = $this->command('upgrade');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('src/app', $errors);
        $this->assertSame($before, $this->tree());
    }

    #[DataProvider('linked')]
    public function testStopsAtALinkedFolder(string $folder): void
    {
        $target = "{$this->root}/elsewhere";
        rename("{$this->root}/$folder", $target);
        PHP_OS_FAMILY === 'Windows'
            ? exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', "{$this->root}/$folder")) . ' ' . escapeshellarg(str_replace('/', '\\', $target)))
            : symlink($target, "{$this->root}/$folder");
        [$code, , $errors] = $this->command('upgrade');
        $this->assertSame(1, $code);
        $this->assertStringContainsString($folder, $errors);
        $this->assertFileDoesNotExist("{$this->root}/src");
        Files::delete("{$this->root}/$folder");
    }

    public static function linked(): array
    {
        return [['pages'], ['skills'], ['skills/mortise-website/references']];
    }

    public function testAFailedMovePutsTheOthersBack(): void
    {
        $before = $this->tree();
        try {
            $this->upgrade(function (string $from, string $to): void {
                str_ends_with($to, 'src/layouts') ? throw new \RuntimeException('locked') : Files::move($from, $to);
            });
            $this->fail('the failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
        $this->assertSame($before, $this->tree());
        $this->assertFileDoesNotExist("{$this->root}/src");
    }

    public function testAMoveThatCannotBeDoneIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        Files::move("{$this->root}/not-there", "{$this->root}/anywhere");
    }

    public function testKeepsAFileOfTheOwnersWithTheNameOfAGuide(): void
    {
        $this->write(['LANGUAGE.md' => "# Languages we speak\n"]);
        $this->upgrade();
        $this->assertSame("# Languages we speak\n", $this->read('LANGUAGE.md'));
    }

    public function testDoesNotWriteThroughALinkedClass(): void
    {
        rename("{$this->root}/app/Bookings.php", "{$this->root}/shared.php");
        if (!@symlink("{$this->root}/shared.php", "{$this->root}/app/Bookings.php")) {
            $this->markTestSkipped('No permission to make a symlink.');
        }
        $this->upgrade();
        $this->assertSame(self::BOOK, $this->read('shared.php'));
    }

    public function testStopsWhenPagesAreInBothPlaces(): void
    {
        $this->write(['src/pages/mine.mor' => 'x']);
        $before = $this->tree();
        [$code, , $errors] = $this->command('upgrade');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('src/pages', $errors);
        $this->assertSame($before, $this->tree());
    }

    public function testAFileThatCannotBeWrittenIsNotASuccess(): void
    {
        chmod("{$this->root}/.gitignore", 0444);
        try {
            [$code, , $errors] = $this->command('upgrade');
        } finally {
            chmod("{$this->root}/.gitignore", 0644);
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('.gitignore', $errors);
    }

    public function testReportsPhpInAnyFolderOfTheProject(): void
    {
        $this->write(['cron/clean.php' => "<?php\nrequire __DIR__ . '/../app/Bookings.php';\n"]);
        $reports = array_map(fn ($d) => "{$d->code} {$d->file}:{$d->line}", (new Upgrade($this->root))->plan()['reports']);
        sort($reports);
        $this->assertSame(['E017 cron/clean.php:2', 'E037 cron/clean.php:2'], $reports);
    }

    public function testAFolderIgnoredFromTheTopStaysIgnored(): void
    {
        $this->write(['.gitignore' => "/app\n"]);
        $this->upgrade();
        $this->assertSame("/src/app\n", $this->read('.gitignore'));
    }

    public function testFinishesAfterBeingStoppedHalfway(): void
    {
        mkdir("{$this->root}/src");
        rename("{$this->root}/app", "{$this->root}/src/app");
        $this->upgrade();
        $this->assertFileExists("{$this->root}/src/pages/index.mor");
        $this->assertStringContainsString("\\Mortise\\root('storage')", $this->read('src/app/Bookings.php'));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->upgrade();
        $before = $this->tree();
        [$code, $out] = $this->command('upgrade');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to do', $out);
        $this->assertSame($before, $this->tree());
    }

    public function testAMistypedOptionDoesNothing(): void
    {
        $before = $this->tree();
        $this->assertSame(2, $this->command('upgrade', '--dryrun')[0]);
        $this->assertSame($before, $this->tree());
    }

    public static function code(): array
    {
        $new = "\\Mortise\\root('storage')";
        $old = "__DIR__ . '/../storage'";

        return [
            'method' => ["class A { function f() { return $old; } }", "class A { function f() { return $new; } }"],
            'closure' => ["\$f = function () { return $old; };", "\$f = function () { return $new; };"],
            'file below' => ["function f() { return __DIR__ . '/../storage/a.jsonl'; }", "function f() { return \\Mortise\\root('storage/a.jsonl'); }"],
            'double quotes' => ['function f() { return __DIR__ . "/../storage"; }', 'function f() { return \\Mortise\\root("storage"); }'],
            'after a string with a brace' => ["function f(\$a) { \$b = \"{\$a}x\"; return $old; }", "function f(\$a) { \$b = \"{\$a}x\"; return $new; }"],
            'constant' => ["class A { const F = $old; }", null],
            'property' => ["class A { public \$f = $old; }", null],
            'parameter' => ["function f(\$a = $old) {}", null],
            'anonymous class constant' => ["function f() { return new class { const F = $old; }; }", null],
            'other folder' => ["function f() { return __DIR__ . '/../storage-old'; }", null],
            'with a variable' => ['function f($x) { return __DIR__ . "/../storage/$x"; }', null],
            'dirname' => ["function f() { return dirname(__DIR__) . '/storage'; }", null],
        ];
    }

    #[DataProvider('code')]
    public function testUseRoot(string $code, ?string $expected): void
    {
        $this->assertSame('<?php ' . ($expected ?? $code), OwnPaths::useRoot("<?php $code"));
    }

    public function testRewritesStorageOnlyInTopLevelAppFiles(): void
    {
        $deeper = "<?php\nnamespace Shop;\nfinal class X { function f() { return __DIR__ . '/../storage'; } }\n";
        $this->write(['app/Shop/X.php' => $deeper]);
        $this->upgrade();
        $this->assertSame($deeper, $this->read('src/app/Shop/X.php'));
        $this->assertSame(str_replace("__DIR__ . '/../storage'", "\\Mortise\\root('storage')", self::BOOK), $this->read('src/app/Bookings.php'));
    }

    public function testReportsEachKindWithItsLine(): void
    {
        $this->write([
            'app/Read.php' => "<?php\n// x\nfunction read() { return dirname(__DIR__) . '/data'; }\n",
            'components/P.mor' => "<p>\n</p>\n<Server>\nfunction load() { __FILE__; }\n</Server>\n",
            'composer.json' => "{\n  \"autoload\": {\n    \"psr-4\": {\"Shop\\\\\": \"app/Shop/\"}\n  }\n}\n",
            'public/api.php' => "<?php\nrequire '../private/app/Bookings.php';\n",
        ]);
        $upgrade = new Upgrade($this->root);
        $dry = $upgrade->plan()['reports'];
        $reports = array_map(fn ($d) => "{$d->code} {$d->file}:{$d->line}", $dry);
        sort($reports);
        $this->assertSame(['E017 composer.json:3', 'E017 public/api.php:2', 'E037 src/app/Read.php:3', 'E037 src/components/P.mor:4'], $reports);
        $this->assertEquals($dry, $upgrade->plan()['reports']);
        $this->upgrade();
        $this->assertStringContainsString('../private/app', $this->read('public/api.php'));
        $this->assertStringContainsString('dirname(__DIR__)', $this->read('src/app/Read.php'));
    }

    public function testMovesTheGuidesAndKeepsOtherSkills(): void
    {
        $this->upgrade();
        $this->assertFileExists("{$this->root}/docs/mortise/LANGUAGE.md");
        $this->assertFileExists("{$this->root}/docs/mortise/website/SKILL.md");
        $this->assertFileDoesNotExist("{$this->root}/LANGUAGE.md");
        $this->assertFileDoesNotExist("{$this->root}/LIVE.md");
        $this->assertFileDoesNotExist("{$this->root}/skills/mortise-website/SKILL.md");
        $this->assertSame('mine', $this->read('skills/mortise-website/notes.md'));
        $this->assertSame('mine', $this->read('skills/mine/SKILL.md'));
        $this->assertFileDoesNotExist("{$this->root}/skills/mortise-website/references/looks.md");
        $this->assertFileDoesNotExist("{$this->root}/.mortise-cache");
    }

    public function testEditsOnlyOldPathsInTheTextFiles(): void
    {
        $this->upgrade();
        $this->assertSame("Read `docs/mortise/LANGUAGE.md` and @docs/mortise/LIVE.md, then `docs/mortise/website/SKILL.md`.\r\nPut classes in src/app/, scripts in `src/client/`; import `client/money.js`. Edit src/pages/index.mor, not `.mortise/`.\r\n", $this->read('AGENTS.md'));
        $this->assertSame("@AGENTS.md\n", $this->read('CLAUDE.md'));
        $this->assertSame("vendor/\n.mortise/\nsrc/app/secrets.php\n/src/pages/drafts/\nstorage/\n", $this->read('.gitignore'));
    }

    public function testAnUpgradedProjectWorks(): void
    {
        $this->upgrade();
        $this->assertSame([], (new Builder($this->root))->check());
        $this->assertSame([], (new TestRunner($this->root))->run(null));
        $this->assertSame(303, (new Builder($this->root))->answer('/book', [])['status']);
        $this->assertFileExists("{$this->root}/storage/b.jsonl");
        $this->assertFileDoesNotExist("{$this->root}/src/storage");
        $this->assertSame([], (new Builder($this->root))->build());
    }

    public static function commands(): array
    {
        return array_map(fn ($c) => [$c], ['check', 'build', 'test', 'list', 'render /', 'context', 'dev', 'init', 'make:page x', 'make:component X']);
    }

    #[DataProvider('commands')]
    public function testAnOldProjectIsToldToUpgrade(string $command): void
    {
        $before = $this->tree();
        [$code, $out, $errors] = $this->command(...explode(' ', $command));
        $this->assertSame(1, $code, $out . $errors);
        $this->assertStringContainsString('mortise upgrade', $out . $errors);
        $this->assertSame($before, $this->tree());
    }

    public function testJsonKeepsItsShapeForAnOldProject(): void
    {
        $this->assertSame('E017', json_decode($this->command('check', '--json')[1], true)[0]['code']);
        $this->assertSame(['status', 'location', 'body', 'problems'], array_keys(json_decode($this->command('render', '/', '--json')[1], true)));
        $this->assertSame(['problems'], array_keys(json_decode($this->command('context')[1], true)));
    }

    public function testSyncOnAnOldProjectSucceedsAndWritesNothing(): void
    {
        $before = $this->tree();
        [$code, $out, $errors] = $this->command('sync');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('mortise upgrade', $out . $errors);
        $this->assertSame($before, $this->tree());
    }
}
