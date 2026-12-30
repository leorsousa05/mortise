<?php
namespace Mortise\Tests;

use Mortise\Compiler\ServerBlock;
use Mortise\CompileError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerBlockTest extends TestCase
{
    public function testParsesDeclarationsAndMethods(): void
    {
        $server = ServerBlock::parse(<<<'PHP'

          layout blog;
          dynamic;
          prop string $title;
          prop ?string $sep = ';';
          prop int|string $id = 0;
          state array $list = [1, 2];
          // a comment
          function load(): void { $this->list = ["{$this->title}"]; }
          static function paths(): array { return []; }
        PHP, 1, 'a.mortise');

        $this->assertSame('blog', $server->layout);
        $this->assertTrue($server->dynamic);
        $this->assertSame(['title', 'sep', 'id'], array_column($server->props, 'name'));
        $this->assertSame(['string', '?string', 'int|string'], array_column($server->props, 'type'));
        $this->assertSame([null, "';'", '0'], array_column($server->props, 'default'));
        $this->assertSame('[1, 2]', $server->state[0]->default);
        $this->assertSame(['load', 'paths'], array_column($server->methods, 'name'));
        $this->assertSame([false, true], array_column($server->methods, 'static'));
        $this->assertSame(9, $server->methods[0]->line);
        $this->assertStringContainsString('["{$this->title}"]', $server->methods[0]->code);
        $this->assertStringStartsWith('static function paths', $server->methods[1]->code);
    }

    public static function invalid(): array
    {
        return [
            'superglobal' => ["\nfunction a() { return \$_GET['x']; }", 'E004', 2],
            'superglobal in string' => ["\nfunction a() { return \"{\$_POST['x']}\"; }", 'E004', 2],
            'globals' => ["\nfunction a() { return \$GLOBALS; }", 'E004', 2],
            'magic method' => ["\n\nfunction __construct() {}", 'E005', 3],
            'render method' => ["function render() {}", 'E005', 1],
            'client prop' => ["prop string \$client;", 'E005', 1],
            'duplicate' => ["prop int \$a;\nstate int \$a;", 'E005', 2],
            'untyped prop' => ["prop \$a;", 'E003', 1],
            'loose statement' => ["\n\$x = 1;", 'E003', 2],
            'syntax error in method' => ["\nfunction a() {\n  return +;\n}", 'E003', 3],
            'unfinished method' => ["function a() {", 'E003', 1],
            'injected default' => ["prop int \$a = 1) {};", 'E003', 1],
            'closing tag' => ["function a() {} ?>", 'E003', 1],
        ];
    }

    #[DataProvider('invalid')]
    public function testRejects(string $src, string $code, int $line): void
    {
        try {
            ServerBlock::parse($src, 1, 'a.mortise');
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame([$code, $line], [$e->diagnostic->code, $e->diagnostic->line], $e->getMessage());
        }
    }
}
