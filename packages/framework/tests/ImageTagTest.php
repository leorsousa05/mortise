<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Runtime\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageTagTest extends TestCase
{
    private const IMAGES = [
        '/a.jpg' => ['width' => 1600, 'height' => 800, 'variants' => [480 => '/_mortise/img/a-480.webp', 1600 => '/_mortise/img/a-1600.webp']],
        '/s.png' => ['width' => 300, 'height' => 200, 'variants' => [300 => '/_mortise/img/s-300.webp']],
        '/my logo.svg' => ['width' => null, 'height' => null, 'variants' => []],
    ];

    private static int $run = 0;

    private static function render(string $page): string
    {
        $compiler = new Compiler(new ComponentMap());
        $class = 'Img' . ++self::$run;
        $file = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($file, $compiler->compile($page, 'p.mor', $class, true));
        require $file;
        unlink($file);

        return (new Renderer(self::IMAGES))->page($class);
    }

    public function testResponsiveImageWithDefaults(): void
    {
        $this->assertSame(
            '<img src="/_mortise/img/a-1600.webp" srcset="/_mortise/img/a-480.webp 480w, /_mortise/img/a-1600.webp 1600w"'
            . ' sizes="100vw" width="1600" height="800" alt="A &quot;b&quot;" loading="lazy" decoding="async">',
            self::render('<Image src="/a.jpg" alt={\'A "b"\'} />')
        );
    }

    public function testOptionsAndSingleWidthAndVector(): void
    {
        $out = self::render('<Image src={"/" . "s.png"} alt="" class="hero {1 + 1}" loading="eager" sizes="50vw" />');
        $this->assertSame(
            '<img src="/_mortise/img/s-300.webp" width="300" height="200" alt="" class="hero 2" loading="eager" fetchpriority="high" decoding="async">',
            $out
        );
        $this->assertSame(
            '<img src="/my%20logo.svg" alt="x" loading="lazy" decoding="async">',
            self::render('<Image src="/my logo.svg" alt="x" />')
        );
    }

    public function testTheImageBelongsToTheCallersStyle(): void
    {
        $out = self::render("<style> img { a: b } </style>\n<head></head><div><Image src=\"/a.jpg\" alt=\"\" /></div>");
        $this->assertMatchesRegularExpression('~<img data-s-\w+ src=~', $out);
    }

    public static function refused(): array
    {
        return [
            'unknown file' => ['<Image src="/no.jpg" alt="" />', \InvalidArgumentException::class],
            'remote' => ['<Image src="https://e.com/a.jpg" alt="" />', \InvalidArgumentException::class],
            'null alt' => ['<Image src="/a.jpg" alt={null} />', \TypeError::class],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusedWhenRendered(string $page, string $error): void
    {
        $this->expectException($error);
        self::render($page);
    }

    public static function invalid(): array
    {
        return array_map(fn ($markup) => [$markup], [
            '<Image src="/a.jpg" />', '<Image alt="" />', '<Image src="/a.jpg" alt="" width="1" />',
            '<Image src="/a.jpg" alt />', '<Image src="/a.jpg" alt="" loading="later" />',
            '<Image src="/a.jpg" alt="">x</Image>', '<Image src="/a.jpg" alt="" alt="" />', '<Image src="/a.jpg" alt="" loading="eager{1}" />',
        ]);
    }

    #[DataProvider('invalid')]
    public function testCompileErrors(string $markup): void
    {
        try {
            self::render($markup);
            $this->fail('compiled');
        } catch (CompileError $e) {
            $this->assertSame('E012', $e->diagnostic->code, $e->getMessage());
        }
    }

    public function testImageIsNotAFreeComponentName(): void
    {
        $this->expectException(CompileError::class);
        (new ComponentMap())->add('Image', 'Image.mor', '<i></i>');
    }
}
