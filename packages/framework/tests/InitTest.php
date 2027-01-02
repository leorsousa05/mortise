<?php
namespace Mortise\Tests;

use Mortise\Cli\Project;
use PHPUnit\Framework\TestCase;

/** "mortise init", and the composer.json at the repository root that Packagist reads. */
final class InitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mortise-init-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function init(): array
    {
        return (new Project($this->root))->init(__DIR__ . '/../../skeleton');
    }

    public function testCopiesTheStarterAndKeepsWhatIsThere(): void
    {
        file_put_contents("{$this->root}/composer.json", '{"require":{"mortise/framework":"^0.1"},"config":{}}');
        mkdir("{$this->root}/config");
        file_put_contents("{$this->root}/config/site.php", 'mine');

        [$written, $kept] = $this->init();

        $this->assertContains('src/pages/index.mor', $written);
        $this->assertContains('.gitignore', $written);
        $this->assertSame(['config/site.php'], $kept);
        $this->assertSame('mine', file_get_contents("{$this->root}/config/site.php"));
        $composer = file_get_contents("{$this->root}/composer.json");
        $this->assertSame('@php vendor/bin/mortise sync', json_decode($composer, true)['scripts']['post-update-cmd']);
        $this->assertStringContainsString('"config": {}', $composer);
    }

    public function testANewSiteHasAClearTop(): void
    {
        $this->init();
        (new Project($this->root))->guides();

        $this->assertSame(['.gitignore', 'AGENTS.md', 'CLAUDE.md', 'config', 'docs', 'public', 'src'], array_values(array_diff(scandir($this->root), ['.', '..'])));
    }

    public function testASecondRunChangesNothing(): void
    {
        file_put_contents("{$this->root}/composer.json", '{"scripts":{"test":"x"}}');
        $this->init();
        [$written] = $this->init();
        $this->assertSame([], $written);
        $this->assertSame('{"scripts":{"test":"x"}}', file_get_contents("{$this->root}/composer.json"));
    }

    public function testWritesNothingThroughALinkThatLeavesTheProject(): void
    {
        $outside = "{$this->root}-outside";
        mkdir($outside);
        is_dir("{$this->root}/src") || mkdir("{$this->root}/src");
        is_dir("{$this->root}/src/pages") && \Mortise\Build\Files::delete("{$this->root}/src/pages");
        symlink($outside, "{$this->root}/src/pages");
        try {
            $this->init();
            $this->fail('a link out of the project was followed');
        } catch (\InvalidArgumentException) {
            $this->assertSame(['.', '..'], scandir($outside));
        } finally {
            rmdir($outside);
        }
    }

    public function testTheTwoComposerFilesAgree(): void
    {
        $root = json_decode(file_get_contents(__DIR__ . '/../../../composer.json'), true);
        $own = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);
        $in = fn (string $path) => "packages/framework/$path";
        $this->assertSame($own['name'], $root['name']);
        $this->assertSame($own['require'], $root['require']);
        $this->assertSame(array_map($in, $own['bin']), $root['bin']);
        $this->assertSame(array_map($in, $own['autoload']['files']), $root['autoload']['files']);
        $this->assertSame(array_map($in, $own['autoload']['psr-4']), $root['autoload']['psr-4']);
    }
}
