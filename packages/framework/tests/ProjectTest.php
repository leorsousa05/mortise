<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Cli\Project;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProjectTest extends SiteTestCase
{
    public function testListsComponentsWithTheirProps(): void
    {
        $this->write(['src/components/form/Input.mor' => "<Server>\nprop string \$name;\nprop int \$max = 10;\n</Server>\n<label><slot /><slot name=\"hint\" /></label>\n<Client>\nexport function mount() {}\n</Client>\n"]);
        $this->assertSame([[
            'name' => 'Input', 'file' => 'src/components/form/Input.mor',
            'props' => [
                ['name' => 'name', 'type' => 'string', 'required' => true, 'default' => null],
                ['name' => 'max', 'type' => 'int', 'required' => false, 'default' => '10'],
            ],
            'slots' => ['default', 'hint'], 'island' => true,
        ]], (new Project($this->root))->components());
    }

    public function testNewPagesAndComponentsPassCheck(): void
    {
        $project = new Project($this->root);
        $this->assertSame('src/pages/about-us.mor', $project->makePage('about-us'));
        $this->assertSame('src/pages/blog/index.mor', $project->makePage('blog/index.mor'));
        $this->assertSame('src/pages/blog/[slug].mor', $project->makePage('blog/[slug]'));
        $this->assertSame('src/components/form/Field.mor', $project->makeComponent('form/Field'));
        $this->write(['src/pages/uses.mor' => self::HEAD . '<Field title="x" />']);

        $this->assertSame([], (new Builder($this->root))->check());
    }

    public function testStoppingDevStopsItsServer(): void
    {
        if (!function_exists('pcntl_exec')) {
            $this->markTestSkipped('Needs pcntl; see docker/Dockerfile');
        }
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = __DIR__ . '/vendor/autoload.php'; require $bin;"]);
        $port = random_int(20000, 60000);
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $process = proc_open([PHP_BINARY, 'run.php', 'dev', "--port=$port"], [1 => $null, 2 => $null], $pipes, $this->root);
        $listening = static fn () => (bool) @fsockopen('127.0.0.1', $port);
        for ($i = 0; $i < 50 && !$listening(); $i++) {
            usleep(100_000);
        }
        $this->assertTrue($listening(), 'did not start');

        proc_terminate($process);
        proc_close($process);
        usleep(300_000);
        $this->assertFalse($listening(), 'the server outlived the command');
    }

    public static function refused(): array
    {
        return [
            ['makePage', '../x'], ['makePage', '/etc/x'], ['makePage', 'a b'], ['makePage', 'index'], ['makePage', ''],
            ['makePage', 'a/[x]/[x]'], ['makePage', '[this]'], ['makePage', 'p/[slot]'], ['makePage', 'blog'], ['makePage', 'b/[id]'],
            ['makeComponent', '../X'], ['makeComponent', 'card'], ['makeComponent', 'Image'], ['makeComponent', 'form/taken'], ['makeComponent', 'other/Taken'],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusesBadOrTakenNames(string $method, string $name): void
    {
        $this->write(['src/components/Taken.mor' => '<i></i>', 'src/pages/blog/index.mor' => 'x', 'src/pages/b/[slug].mor' => 'x']);
        $this->expectException(\InvalidArgumentException::class);
        (new Project($this->root))->$method($name);
    }

    public function testSyncCopiesTheFrameworkDocsOverOldOnes(): void
    {
        $this->write(['from/LANGUAGE.md' => 'new', 'from/.claude/skills/a/SKILL.md' => 's', 'LANGUAGE.md' => 'old']);
        $this->assertSame(['.claude/skills/a/SKILL.md', 'LANGUAGE.md'], (new Project($this->root))->sync("{$this->root}/from"));
        $this->assertSame('new', file_get_contents("{$this->root}/LANGUAGE.md"));
        $this->assertSame([], (new Project($this->root))->sync("{$this->root}/none"));
    }

    public function testSyncDoesNotWriteThroughALinkedFolder(): void
    {
        $this->write(['from/.claude/skills/a/SKILL.md' => 'new', 'work/x' => '']);
        $outside = sys_get_temp_dir() . '/mortise-outside-' . bin2hex(random_bytes(4));
        mkdir("$outside/a", 0777, true);
        file_put_contents("$outside/a/SKILL.md", 'keep');
        mkdir("{$this->root}/.claude");
        symlink($outside, "{$this->root}/.claude/skills");
        try {
            (new Project($this->root))->sync("{$this->root}/from");
            $this->fail('wrote outside the project');
        } catch (\InvalidArgumentException) {
            $this->assertSame('keep', file_get_contents("$outside/a/SKILL.md"));
        } finally {
            exec('rm -rf ' . escapeshellarg($outside));
        }
    }

    public function testSyncDoesNotWriteThroughALink(): void
    {
        $this->write(['from/LANGUAGE.md' => 'new', 'elsewhere' => 'keep']);
        symlink("{$this->root}/elsewhere", "{$this->root}/LANGUAGE.md");
        (new Project($this->root))->sync("{$this->root}/from");
        $this->assertSame('keep', file_get_contents("{$this->root}/elsewhere"));
        $this->assertSame('new', file_get_contents("{$this->root}/LANGUAGE.md"));
    }

    public function testNewPagesWithTheSameNameOrAParameterDoNotRepeatEachOther(): void
    {
        $project = new Project($this->root);
        $project->makePage('about');
        $project->makePage('company/about');
        $project->makePage('blog/[slug]');
        $project->makePage('news/index');
        $project->makePage('old/news/index');
        $file = "{$this->root}/src/pages/blog/[slug].mor";
        file_put_contents($file, str_replace('return [];', "return [['slug' => 'a'], ['slug' => 'b']];", file_get_contents($file)));

        $this->assertSame([], (new Builder($this->root))->check());
    }
}
