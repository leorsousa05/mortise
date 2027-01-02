<?php
namespace Mortise\Tests;

use Mortise\Compiler\BlockSplitter;
use Mortise\CompileError;
use PHPUnit\Framework\TestCase;

final class BlockSplitterTest extends TestCase
{
    public function testSplitsBlocksAndKeepsMarkupLineNumbers(): void
    {
        $src = "<Server>\nprop string \$a;\n</Server>\n<h1>{\$a}</h1>\n<style> h1 { x: y } </style>\n<Client>\nexport function mount() {}\n</Client>\n";
        $blocks = BlockSplitter::split($src, 'a.mor');

        $this->assertSame("\nprop string \$a;\n", $blocks->server);
        $this->assertSame(1, $blocks->serverLine);
        $this->assertSame(' h1 { x: y } ', $blocks->style);
        $this->assertSame(5, $blocks->styleLine);
        $this->assertSame("\nexport function mount() {}\n", $blocks->client);
        $this->assertSame(3, substr_count(strstr($blocks->markup, '<h1>', true), "\n"));
        $this->assertSame(substr_count($src, "\n"), substr_count($blocks->markup, "\n"));
    }

    public function testClosingTagInsideStringDoesNotEndTheBlock(): void
    {
        $server = "\nfunction a() { return '</Server>'; } // it's </Server>\n";
        $blocks = BlockSplitter::split("<Server>$server</Server>\n<p></p>", 'a.mor');
        $this->assertSame($server, $blocks->server);

        $js = "\nconst s = '</Client>';\n";
        $this->assertSame($js, BlockSplitter::split("<Client>$js</Client>", 'a.mor')->client);
    }

    public function testMarkupOnlyAndIndentedTagsStayMarkup(): void
    {
        $src = "<div>\n  <style>a{}</style>\n</div>";
        $blocks = BlockSplitter::split($src, 'a.mor');
        $this->assertNull($blocks->style);
        $this->assertSame($src, $blocks->markup);
    }

    public function testUnclosedAndDuplicateBlocksReportTheirLine(): void
    {
        foreach (["<p></p>\n<Server>\n\$x = 'oops</Server>" => 'E001', "<style>a</style>\n<style>b</style>" => 'E002'] as $src => $code) {
            try {
                BlockSplitter::split($src, 'a.mor');
                $this->fail($src);
            } catch (CompileError $e) {
                $this->assertSame([$code, 2], [$e->diagnostic->code, $e->diagnostic->line]);
            }
        }
    }
    public function testReadsTheCapitalizedBlocks(): void
    {
        $blocks = BlockSplitter::split("<Server>\nprop int \$a;\n</Server>\n<p></p>\n<Client>\nexport function mount() {}\n</Client>", 'src/components/A.mor');
        $this->assertStringContainsString('prop int', $blocks->server);
        $this->assertStringContainsString('mount', $blocks->client);
    }

    public function testTheOldSpellingNamesTheNewOne(): void
    {
        foreach (['server' => 'Server', 'client' => 'Client'] as $old => $new) {
            try {
                BlockSplitter::split("<$old>\n</$old>\n<p></p>", 'src/pages/a.mor');
                $this->fail("<$old> was accepted");
            } catch (CompileError $e) {
                $this->assertStringContainsString("<$old> is now written <$new>", $e->getMessage());
            }
        }
    }

    public function testBlockNamesAreNotComponentNames(): void
    {
        foreach (['Server', 'Live', 'Client'] as $name) {
            try {
                (new \Mortise\Compiler\ComponentMap())->add($name, "src/components/$name.mor", '<p></p>');
                $this->fail("$name was accepted");
            } catch (CompileError $e) {
                $this->assertStringContainsString('is a block name', $e->getMessage());
            }
        }
    }
    public function testAnIndentedBlockNamesTheRightSpelling(): void
    {
        foreach (['<Server>', '<server>', '<SERVER>'] as $tag) {
            try {
                \Mortise\Compiler\MarkupParser::parse("<div>\n  $tag</div>", 'src/pages/a.mor');
                $this->fail("$tag was accepted");
            } catch (CompileError $e) {
                $this->assertStringContainsString('Write <Server> at the start of a line', $e->getMessage());
            }
        }
    }
}
