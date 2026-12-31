<?php
namespace Mortise\Tests;

use Mortise\Build\ImageOptimizer;
use Mortise\CompileError;
use PHPUnit\Framework\TestCase;

final class ImageOptimizerTest extends TestCase
{
    private string $public;
    private string $out;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/mortise-img-' . getmypid() . '-' . $this->name();
        exec('rm -rf ' . escapeshellarg($root));
        mkdir($this->public = "$root/public/img", 0777, true);
        $this->public = "$root/public";
        $this->out = "$root/out";
    }

    private function gd(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('Needs GD with WebP; see docker/Dockerfile');
        }
    }

    private function optimize(): array
    {
        return ImageOptimizer::optimize($this->public, $this->out);
    }

    private function picture(string $name, int $width, int $height, string $type = 'jpeg'): string
    {
        $image = imagecreatetruecolor($width, $height);
        ("image$type")($image, $path = "{$this->public}/img/$name");

        return $path;
    }

    public function testMakesWebpWidthsAndNeverUpscales(): void
    {
        $this->gd();
        $this->picture('big.jpg', 2000, 1000);
        $this->picture('mid photo.JPG', 700, 350);
        $this->picture('small.png', 300, 200, 'png');
        $images = $this->optimize();

        $this->assertSame([1600, 800], [$images['/img/big.jpg']['width'], $images['/img/big.jpg']['height']]);
        $this->assertSame([480, 960, 1600], array_keys($images['/img/big.jpg']['variants']));
        $this->assertSame([480, 700], array_keys($images['/img/mid photo.JPG']['variants']));
        $this->assertSame([300], array_keys($images['/img/small.png']['variants']));

        $url = $images['/img/mid photo.JPG']['variants'][480];
        $this->assertMatchesRegularExpression('~^/_mortise/img/mid-photo-[0-9a-f]{10}-480\.webp$~', $url);
        $this->assertSame([480, 240, IMAGETYPE_WEBP], array_slice(getimagesize($this->out . $url), 0, 3));
    }

    public function testKeepsWhatItAlreadyMade(): void
    {
        $this->gd();
        $this->picture('a.jpg', 100, 100);
        $url = $this->optimize()['/img/a.jpg']['variants'][100];
        touch($this->out . $url, 1000);
        $this->optimize();
        clearstatcache();
        $this->assertSame(1000, filemtime($this->out . $url));
    }

    public function testKeepsTransparency(): void
    {
        $this->gd();
        $image = imagecreatetruecolor(600, 600);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 127));
        imagepng($image, "{$this->public}/img/clear.png");
        $webp = imagecreatefromwebp($this->out . $this->optimize()['/img/clear.png']['variants'][480]);
        $this->assertSame(127, imagecolorsforindex($webp, imagecolorat($webp, 5, 5))['alpha']);
    }

    public function testTurnsAPhotoTheWayTheCameraHeldIt(): void
    {
        $this->gd();
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 9, 19, 0xFF0000);
        ob_start();
        imagejpeg($image, null, 100);
        $jpeg = ob_get_clean();
        // APP1 with one TIFF tag: Orientation = 6 (turn a quarter clockwise to view).
        $tiff = "MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $exif = "Exif\0\0$tiff";
        file_put_contents("{$this->public}/img/side.jpg", substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        $entry = $this->optimize()['/img/side.jpg'];
        $this->assertSame([20, 40], [$entry['width'], $entry['height']]);
        $webp = imagecreatefromwebp($this->out . $entry['variants'][20]);
        // The red left edge is now at the top.
        $top = imagecolorsforindex($webp, imagecolorat($webp, 10, 3));
        $bottom = imagecolorsforindex($webp, imagecolorat($webp, 10, 36));
        $this->assertGreaterThan(200, $top['red']);
        $this->assertLessThan(60, $bottom['red']);
    }

    public function testTooTallForWebpIsAnErrorAndCachesNothing(): void
    {
        $this->gd();
        $this->picture('tall.png', 100, 17000, 'png');
        try {
            $this->optimize();
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame('E016', $e->diagnostic->code);
        }
        $this->assertSame([], glob("{$this->out}/_mortise/img/*"));
    }

    public function testKeepsTransparencyGivenAsOneColour(): void
    {
        $this->gd();
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, 0xFF0000);
        imagecolortransparent($image, 0xFF0000);
        imagepng($image, "{$this->public}/img/key.png");
        $webp = imagecreatefromwebp($this->out . $this->optimize()['/img/key.png']['variants'][8]);
        $this->assertSame(127, imagecolorsforindex($webp, imagecolorat($webp, 4, 4))['alpha']);
    }

    public function testOddSvgSizes(): void
    {
        foreach (['a' => 'viewBox="0 0 . ."', 'b' => 'viewBox="0 0 1e3 500"', 'c' => 'viewBox="0 0 .5 .2"'] as $name => $attributes) {
            file_put_contents("{$this->public}/img/$name.svg", "<svg $attributes/>");
        }
        file_put_contents("{$this->public}/img/d.svg", '<!-- <svg width="1" height="1"> --><svg width="50" height="60"/>');
        $sizes = array_map(fn ($e) => [$e['width'], $e['height']], array_values($this->optimize()));
        $this->assertSame([[null, null], [1000, 500], [1, 1], [50, 60]], $sizes);
    }

    public function testFollowsLinkedFoldersButNotLoops(): void
    {
        mkdir($shared = dirname($this->public) . '/shared');
        file_put_contents("$shared/s.svg", '<svg width="1" height="1"/>');
        symlink($shared, "{$this->public}/linked");
        symlink($this->public, "{$this->public}/img/loop");
        $this->assertSame(['/linked/s.svg'], array_keys($this->optimize()));
    }

    public function testVeryLongFileName(): void
    {
        $this->gd();
        $this->picture(str_repeat('a', 240) . '.jpg', 10, 10);
        $this->assertCount(1, $this->optimize());
    }

    public function testSvgAndGifPassThroughWithTheirSize(): void
    {
        file_put_contents("{$this->public}/img/a b.svg", '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 12"/>');
        file_put_contents("{$this->public}/img/dot.gif", "GIF89a\x02\x00\x03\x00\x00\x00\x00;");
        mkdir("{$this->public}/_mortise");
        file_put_contents("{$this->public}/_mortise/x.svg", '<svg/>');
        $images = $this->optimize();

        $this->assertSame(['width' => 24, 'height' => 12, 'variants' => []], $images['/img/a b.svg']);
        $this->assertSame(['width' => 2, 'height' => 3, 'variants' => []], $images['/img/dot.gif']);
        $this->assertCount(2, $images);
    }

    public static function broken(): array
    {
        return [
            'not an image' => ['nope'],
            'truncated' => ["\xFF\xD8\xFF"],
            'too large to decode' => ["\x89PNG\r\n\x1a\n\0\0\0\x0DIHDR" . pack('NN', 30000, 30000) . "\x08\x02\0\0\0\0\0\0\0"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('broken')]
    public function testBrokenOrHugeImageIsAnError(string $bytes): void
    {
        $this->gd();
        file_put_contents("{$this->public}/img/bad.png", $bytes);
        try {
            $this->optimize();
            $this->fail('accepted');
        } catch (CompileError $e) {
            $this->assertSame(['E016', 'public/img/bad.png'], [$e->diagnostic->code, $e->diagnostic->file]);
        }
    }

    public function testMissingGdMattersOnlyWhenThereAreImages(): void
    {
        if (function_exists('imagewebp')) {
            $this->markTestSkipped('GD is installed here');
        }
        $this->assertSame([], $this->optimize());
        file_put_contents("{$this->public}/img/a.jpg", 'x');
        $this->expectException(CompileError::class);
        $this->optimize();
    }
}
