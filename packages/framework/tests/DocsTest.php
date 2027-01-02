<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\Files;
use Mortise\Cli\Project;

/** What an agent reads has to be true: the starter site and every example in the docs pass "check". */
final class DocsTest extends SiteTestCase
{
    private const AI = __DIR__ . '/../ai';
    private const SKILLS = __DIR__ . '/../../../skills';
    private const SKELETON = __DIR__ . '/../../skeleton';
    /** All a new site has left to do: it needs a share picture, which only its owner can give. */
    private const NO_PICTURE = [['W003', 'config/site.php', 1]];

    private function check(): array
    {
        return array_map(fn ($d) => [$d->code, $d->file, $d->line], (new Builder($this->root))->check());
    }

    /** Replaces the little test site with the one a new user gets. */
    private function useSkeleton(): void
    {
        foreach (['config', 'src', 'public'] as $folder) {
            Files::delete("{$this->root}/$folder");
            Files::copy(self::SKELETON . "/$folder", "{$this->root}/$folder");
        }
    }

    public function testTheStarterSiteIsCleanAndBuilds(): void
    {
        $this->useSkeleton();
        $this->assertSame(self::NO_PICTURE, $this->check());
        $this->assertSame([], (new Builder($this->root))->build());
    }

    public function testEveryExampleInTheDocsPassesCheck(): void
    {
        $this->useSkeleton();
        $examples = [];
        foreach (Files::all(self::AI) as $name => $path) {
            // ```mor path/to/file.mor
            preg_match_all('/^```mor (\S+)\n(.*?)^```$/ms', file_get_contents($path), $blocks, PREG_SET_ORDER);
            foreach ($blocks as [, $file, $source]) {
                $this->assertTrue(($examples[$file] ?? $source) === $source, "$name: a second, different $file");
                $examples[$file] = $source;
            }
        }
        $this->assertGreaterThan(8, count($examples));
        $this->write($examples + ['public/photo.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="3"/>',
            'public/stock.json' => '[{"bread": "Rye", "left": 3}]']);

        $this->assertSame(self::NO_PICTURE, $this->check());
    }

    public function testEveryRecipeInTheSkillPassesCheck(): void
    {
        $this->useSkeleton();
        preg_match_all('/^```(?:mor|php) (\S+)\n(.*?)^```$/ms', file_get_contents(self::SKILLS . '/mortise-website/references/recipes.md'), $blocks);
        $this->assertCount(8, $blocks[1]);
        $this->write(array_combine($blocks[1], $blocks[2]));

        $this->assertSame(self::NO_PICTURE, $this->check());
    }

    public function testEveryHeadHelperIsInACheckedExample(): void
    {
        preg_match_all('/^```mor \S+\n(.*?)^```$/ms', file_get_contents(self::AI . '/LANGUAGE.md'), $blocks);
        foreach (['article', 'product', 'faq', 'localBusiness'] as $helper) {
            $this->assertStringContainsString("\$head->$helper(", implode($blocks[1]), $helper);
        }
    }

    public function testSyncBringsTheReferenceAndSkills(): void
    {
        $written = (new Project($this->root))->guides();
        // SKILL.md names every reference file, and names no file that is not there.
        preg_match_all('~references/\w+\.md~', file_get_contents(self::SKILLS . '/mortise-website/SKILL.md'), $named);
        $expected = ['docs/mortise/LANGUAGE.md', 'docs/mortise/LIVE.md',
            ...array_map(fn ($file) => "docs/mortise/website/$file", [...$named[0], 'SKILL.md'])];
        sort($expected);
        sort($written);
        $this->assertSame($expected, $written);
        $skill = self::SKILLS . '/mortise-website/SKILL.md';
        foreach ([__DIR__ . '/../../skeleton/AGENTS.md', self::AI . '/LANGUAGE.md'] as $file) {
            $this->assertStringContainsString('docs/mortise/website/SKILL.md', file_get_contents($file), $file);
        }
        foreach ([__DIR__ . '/../../skeleton/AGENTS.md', $skill] as $file) {
            $this->assertStringContainsString('docs/mortise/LANGUAGE.md', file_get_contents($file), $file);
        }
        $this->assertLessThanOrEqual(400, count(file(self::AI . '/LANGUAGE.md')));
    }

    public function testEveryCommandIsDocumented(): void
    {
        $reference = file_get_contents(self::AI . '/LANGUAGE.md');
        foreach (['dev', 'check', 'build', 'list', 'make:page', 'make:component', 'sync', 'test', 'guide'] as $command) {
            $this->assertStringContainsString("mortise $command", $reference, $command);
        }
    }
}
