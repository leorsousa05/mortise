<?php
namespace Mortise\Tests;

use Mortise\Compiler\BlockSplitter;
use Mortise\Compiler\MarkupParser;
use Mortise\Compiler\ServerBlock;
use Mortise\CompileError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReviewRegressionTest extends TestCase
{
    public function testByteOrderMarkDoesNotPublishTheServerBlock(): void
    {
        $blocks = BlockSplitter::split("\xEF\xBB\xBF<server>\nprop string \$a;\n</server>", 'a.mortise');
        $this->assertNotNull($blocks->server);
        $this->assertStringNotContainsString('prop', $blocks->markup);
    }

    public static function markup(): array
    {
        return [
            'indented server' => ["  <server>secret</server>", 'E007', 1],
            'indented client' => ["<p>\n <client>x</client></p>", 'E007', 2],
            'php tag' => ["\n<?= 1 ?>", 'E007', 2],
            'php tag in attribute' => ['<p title="<?php f() ?>"></p>', 'E007', 1],
            'php tag in declaration' => ['<!x <?php f() ?>>', 'E007', 1],
            'interpolated superglobal' => ['{"${_GET[\'q\']}"}', 'E004', 1],
            'variable variable' => ['{${"_GET"}}', 'E004', 1],
            'yield' => ['{yield 1}', 'E006', 1],
            'line after blank lines' => ["{\n\n\$_GET}", 'E004', 3],
            'line in each' => ["{#each\n\n\$_GET as \$v}{/each}", 'E004', 3],
            'line in else if' => ["{#if \$a}\n{:else if \$b &&\n\n\$_GET}\n{/if}", 'E004', 4],
        ];
    }

    #[DataProvider('markup')]
    public function testRejectsMarkup(string $markup, string $code, int $line): void
    {
        $this->assertFails(fn () => MarkupParser::parse($markup, 'a.mortise'), $code, $line);
    }

    public static function server(): array
    {
        return [
            'bodyless method swallows the next' => ['function a(); function b() {}', 'E003'],
            'escapes the class' => ['function a(); } phpinfo(); { {}', 'E003'],
            'variable variable' => ['function a() { return $$x; }', 'E004'],
            'empty layout' => ['layout ;', 'E003'],
            'layout path' => ["layout '../../x';", 'E003'],
            'two layouts' => ['layout a; layout b;', 'E005'],
            'split type name' => ['prop str ing $a;', 'E003'],
            'double pipe' => ['prop int||string $a;', 'E003'],
            'numeric type' => ['prop 1 $b;', 'E003'],
        ];
    }

    #[DataProvider('server')]
    public function testRejectsServer(string $src, string $code): void
    {
        $this->assertFails(fn () => ServerBlock::parse($src, 1, 'a.mortise'), $code, 1);
    }

    public function testBareLessThanCannotStartATagWithWhatFollows(): void
    {
        $nodes = MarkupParser::parse('<<!-- -->{$x}>', 'a.mortise');
        $this->assertSame('&lt;', $nodes[0]->text);
    }

    public function testAcceptsWhatIsValid(): void
    {
        $this->assertSame('blog-post', ServerBlock::parse('layout blog-post;', 1, 'a.mortise')->layout);
        $this->assertNotEmpty(MarkupParser::parse('{#if $a}{:else if($b)}{/if}', 'a.mortise'));
        $this->assertNotEmpty(MarkupParser::parse(str_repeat('< ', 200000), 'a.mortise'));
        ServerBlock::parse('function a() { return "\400"; }', 1, 'a.mortise');
    }

    private function assertFails(callable $run, string $code, int $line): void
    {
        try {
            $run();
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame([$code, $line], [$e->diagnostic->code, $e->diagnostic->line], $e->getMessage());
        }
    }
}
