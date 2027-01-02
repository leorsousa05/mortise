<?php
namespace Mortise\Tests;

use Mortise\Build\Builder;
use Mortise\Build\OwnPaths;
use PHPUnit\Framework\Attributes\DataProvider;

/** __DIR__ follows the file, so a path built on it breaks, without a word, when the file moves under src/. */
final class OwnPathsTest extends SiteTestCase
{
    public static function paths(): array
    {
        return [
            'two up' => ["__DIR__ . '/../../storage'", true],
            'into a top folder name' => ["__DIR__ . '/../storage'", true],
            'a folder for uploads' => ["__DIR__ . '/../uploads'", true],
            'interpolated' => ['__DIR__ . "/../storage/$x"', true],
            'dirname' => ["dirname(__DIR__) . '/storage'", true],
            'dirname alone is src/' => ['dirname(__DIR__)', true],
            'dirname with levels' => ['dirname(__FILE__, 3)', true],
            'wrapped concatenation' => ["dirname(__DIR__ . '/x', 2)", true],
            'beside the file' => ["__DIR__ . '/data.json'", false],
            'another source folder' => ['dirname(__DIR__) . "/components/$f"', false],
            'down from above' => ["__DIR__ . '/../../app/B.php'", false, 'src/app/Shop/A.php'],
        ];
    }

    #[DataProvider('paths')]
    public function testFollowsAPath(string $expression, bool $out, string $file = 'src/app/A.php'): void
    {
        $this->assertSame([['line' => 2, 'out' => $out]], OwnPaths::uses("<?php\n\$a = $expression;", $file));
    }

    public function testAStringOrACommentIsNotAUse(): void
    {
        $this->assertSame([], OwnPaths::uses("<?php \$a = '__DIR__'; // __DIR__", 'src/app/A.php'));
    }

    /** @return list<array{string, string, int}> */
    private function problems(array $files): array
    {
        $this->write($files);

        return array_map(fn ($p) => [$p->code, $p->file, $p->line], (new Builder($this->root))->check());
    }

    public function testCheckReportsItInAClass(): void
    {
        $this->assertSame([['E037', 'src/app/Store.php', 4]], $this->problems([
            'src/app/Store.php' => "<?php\nfinal class Store\n{\n    public static function file(): string { return dirname(__DIR__) . '/storage/a'; }\n}\n",
        ]));
    }

    public function testCheckReportsEveryUseInAPage(): void
    {
        $this->assertSame([['E037', 'src/pages/index.mor', 3]], $this->problems([
            'src/pages/index.mor' => "<Server>\nfunction load() {\n    is_file(__DIR__ . '/x');\n}\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>\n<p>x</p>",
        ]));
    }

    public function testTextOnAPageIsNotAUse(): void
    {
        $this->assertSame([], $this->problems(['src/pages/index.mor' => self::HEAD . '<p>__DIR__</p>']));
    }
}
