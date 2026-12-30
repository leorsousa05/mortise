<?php
namespace Mortise\Tests;

use Mortise\Compiler\BlockSplitter;
use Mortise\CompileError;
use PHPUnit\Framework\TestCase;

final class BlockSplitterTest extends TestCase
{
    public function testSplitsBlocksAndKeepsMarkupLineNumbers(): void
    {
        $src = "<server>\nprop string \$a;\n</server>\n<h1>{\$a}</h1>\n<style> h1 { x: y } </style>\n<client>\nexport function mount() {}\n</client>\n";
        $blocks = BlockSplitter::split($src, 'a.mortise');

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
        $server = "\nfunction a() { return '</server>'; } // it's </server>\n";
        $blocks = BlockSplitter::split("<server>$server</server>\n<p></p>", 'a.mortise');
        $this->assertSame($server, $blocks->server);

        $js = "\nconst s = '</client>';\n";
        $this->assertSame($js, BlockSplitter::split("<client>$js</client>", 'a.mortise')->client);
    }

    public function testMarkupOnlyAndIndentedTagsStayMarkup(): void
    {
        $src = "<div>\n  <style>a{}</style>\n</div>";
        $blocks = BlockSplitter::split($src, 'a.mortise');
        $this->assertNull($blocks->style);
        $this->assertSame($src, $blocks->markup);
    }

    public function testUnclosedAndDuplicateBlocksReportTheirLine(): void
    {
        foreach (["<p></p>\n<server>\n\$x = 'oops</server>" => 'E001', "<style>a</style>\n<style>b</style>" => 'E002'] as $src => $code) {
            try {
                BlockSplitter::split($src, 'a.mortise');
                $this->fail($src);
            } catch (CompileError $e) {
                $this->assertSame([$code, 2], [$e->diagnostic->code, $e->diagnostic->line]);
            }
        }
    }
}
