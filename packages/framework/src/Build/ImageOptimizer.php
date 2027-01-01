<?php
namespace Mortise\Build;

use Mortise\Code;
use Mortise\CompileError;

/**
 * Makes WebP copies of every picture under public/. All of them, because which one a page shows
 * is only known when it renders.
 */
final class ImageOptimizer
{
    private const WIDTHS = [480, 960, 1600];
    private const RASTER = ['jpg', 'jpeg', 'png', 'webp'];
    private const MAX_PIXELS = 60_000_000;
    private const QUALITY = 80;
    /** The WebP format cannot hold more on one side. */
    private const MAX_SIDE = 16383;
    /** Part of every output name: raise it when the copies would come out differently. */
    private const RECIPE = 'v1-q' . self::QUALITY;

    /**
     * @param string $out where "/_mortise/img/…" is written; files already there are kept
     * @return array<string, array{width: ?int, height: ?int, variants: array<int, string>}> by public URL
     */
    public static function optimize(string $public, string $out): array
    {
        $images = [];
        foreach (self::files($public) as $url => $path) {
            $type = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($type, self::RASTER, true)) {
                $images[$url] = self::raster($path, "public$url", $out);
            } elseif ($type === 'svg' || $type === 'gif') {
                [$width, $height] = $type === 'svg' ? self::svgSize($path) : (@getimagesize($path) ?: [null, null]);
                $images[$url] = ['width' => $width, 'height' => $height, 'variants' => []];
            }
        }

        return $images;
    }

    /** @return iterable<string, string> file path by URL, in a stable order */
    private static function files(string $public): iterable
    {
        if (!is_dir($public)) {
            return [];
        }
        $files = [];
        $directory = new \RecursiveDirectoryIterator($public, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS);
        // Linked folders are followed, except a link back to a folder that holds it.
        $all = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator($directory, static fn (\SplFileInfo $file) =>
            !($file->isDir() && Files::isLink($file->getPathname()) && str_starts_with(Files::real($file->getPath()) . '/', Files::real($file->getPathname()) . '/'))));
        foreach ($all as $file) {
            $url = str_replace('\\', '/', substr($file->getPathname(), strlen(rtrim($public, '/'))));
            // Our own output is not input.
            // Hidden files are not published, pictures and the copies made of them included.
            if ($file->isFile() && !str_starts_with($url, '/_mortise/') && !preg_match(DevServer::HIDDEN, ltrim($url, '/'))) {
                $files[$url] = $file->getPathname();
            }
        }
        ksort($files);

        return $files;
    }

    private static function raster(string $path, string $name, string $out): array
    {
        if (!function_exists('imagewebp')) {
            self::fail($name, 'Images need the PHP GD extension with WebP support');
        }
        [$width, $height, $type] = @getimagesize($path) ?: self::fail($name, 'This is not an image PHP can read');
        // The orientation swaps the sides for quarter turns.
        $turn = $type === IMAGETYPE_JPEG ? self::orientation($path) : 1;
        [$seenWidth, $seenHeight] = $turn >= 5 ? [$height, $width] : [$width, $height];

        $widths = array_filter(self::WIDTHS, fn (int $w) => $w < $seenWidth);
        $widths = array_unique([...$widths, min($seenWidth, max(self::WIDTHS))]);

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($path, PATHINFO_FILENAME))), '-') ?: 'image';
        $hash = substr(hash('sha256', self::RECIPE . hash_file('sha256', $path)), 0, 10);
        $prefix = '/_mortise/img/' . substr($slug, 0, 60) . "-$hash";
        $variants = [];
        foreach ($widths as $w) {
            $variants[$w] = "$prefix-$w.webp";
        }

        $largest = max($widths);
        $tallest = max(1, (int) round($seenHeight * $largest / $seenWidth));
        // Asked to write more, GD only warns and leaves an empty file.
        if ($tallest > self::MAX_SIDE) {
            self::fail($name, "{$seenWidth}x{$seenHeight} is too tall for WebP; its copy would be over " . self::MAX_SIDE . ' px');
        }

        $missing = array_filter($variants, fn (string $url) => !is_file($out . $url));
        if ($missing) {
            $image = self::decode($path, $name, $type, $width, $height, $turn);
            if (!is_dir("$out/_mortise/img")) {
                mkdir("$out/_mortise/img", 0755, true);
            }
            foreach ($missing as $w => $url) {
                self::write($image, $w, max(1, (int) round($seenHeight * $w / $seenWidth)), $out . $url, $name);
            }
        }

        return ['width' => $largest, 'height' => $tallest, 'variants' => $variants];
    }

    private static function decode(string $path, string $name, int $type, int $width, int $height, int $turn): \GdImage
    {
        self::checkMemory($name, $width, $height);
        $image = @match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($path),
            IMAGETYPE_PNG => imagecreatefrompng($path),
            IMAGETYPE_WEBP => imagecreatefromwebp($path),
            default => false,
        };
        if ($image === false) {
            self::fail($name, 'The image could not be decoded (damaged, or an animated WebP)');
        }
        imagepalettetotruecolor($image);
        // PNG can name one colour as see-through; resampling would not know, so it becomes real alpha.
        if (imagecolortransparent($image) >= 0) {
            $alpha = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagealphablending($alpha, false);
            imagefill($alpha, 0, 0, imagecolorallocatealpha($alpha, 0, 0, 0, 127));
            imagecopy($alpha, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            $image = $alpha;
        }

        // EXIF orientation: imagerotate() turns anticlockwise.
        $angle = [3 => 180, 5 => 270, 6 => 270, 7 => 270, 8 => 90][$turn] ?? 0;
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
        }
        $flip = [2 => IMG_FLIP_HORIZONTAL, 4 => IMG_FLIP_VERTICAL, 5 => IMG_FLIP_HORIZONTAL, 7 => IMG_FLIP_VERTICAL][$turn] ?? null;
        if ($flip !== null) {
            imageflip($image, $flip);
        }

        return $image;
    }

    private static function write(\GdImage $source, int $width, int $height, string $to, string $name): void
    {
        $resized = imagecreatetruecolor($width, $height);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        // Renamed into place, so an interrupted build leaves no half file to be reused.
        // "dev" and "build" may encode the same picture at once.
        $part = "$to." . getmypid() . '.part';
        if (!imagewebp($resized, $part, self::QUALITY) || !filesize($part) || !rename($part, $to)) {
            self::fail($name, "Could not write $to");
        }
    }

    /** Running out of memory would kill the build with no hint which file did it. */
    private static function checkMemory(string $name, int $width, int $height): void
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        // Four bytes a pixel, twice over for the turned copy.
        $needed = $width * $height * 10;
        if ($width * $height > self::MAX_PIXELS || ($limit > 0 && memory_get_usage() + $needed > $limit)) {
            self::fail($name, "{$width}x{$height} is too large to process; shrink it or raise memory_limit");
        }
    }

    /** The EXIF orientation of a JPEG (1 to 8), read here so that no extension is needed. */
    private static function orientation(string $path): int
    {
        // EXIF sits in one of the first segments, each at most 64 KiB.
        $head = file_get_contents($path, false, null, 0, 262144);
        for ($at = 2; $at + 4 <= strlen($head) && $head[$at] === "\xFF"; $at += 2 + $length) {
            $length = unpack('n', $head, $at + 2)[1];
            if ($head[$at + 1] !== "\xE1" || substr($head, $at + 4, 6) !== "Exif\0\0") {
                if ($head[$at + 1] === "\xDA") {
                    break;
                }
                continue;
            }
            $tiff = substr($head, $at + 10, max(0, $length - 8));
            [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
            if (strlen($tiff) < 8) {
                break;
            }
            $directory = unpack($long, $tiff, 4)[1];
            if ($directory + 2 > strlen($tiff)) {
                break;
            }
            $count = unpack($short, $tiff, $directory)[1];
            for ($i = 0; $i < $count && $directory + 14 + $i * 12 <= strlen($tiff); $i++) {
                $entry = $directory + 2 + $i * 12;
                if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                    $value = unpack($short, $tiff, $entry + 8)[1];

                    return $value >= 1 && $value <= 8 ? $value : 1;
                }
            }
            break;
        }

        return 1;
    }

    /** @return array{?int, ?int} from width/height, else viewBox */
    private static function svgSize(string $path): array
    {
        $head = preg_replace('/<!--.*?(-->|$)/s', '', (string) file_get_contents($path, false, null, 0, 65536));
        if (!preg_match('/<svg\b[^>]*>/i', $head, $root)) {
            return [null, null];
        }
        $attribute = static fn (string $name) => preg_match("/\\s$name\\s*=\\s*([\"'])(.*?)\\1/s", $root[0], $m) ? trim($m[2]) : '';
        $sizes = [
            [preg_replace('/px$/', '', $attribute('width')), preg_replace('/px$/', '', $attribute('height'))],
            array_slice(preg_split('/[\s,]+/', $attribute('viewBox')), 2),
        ];
        foreach ($sizes as $size) {
            if (count($size) === 2 && is_numeric($size[0]) && is_numeric($size[1]) && $size[0] > 0 && $size[1] > 0) {
                return [max(1, (int) round((float) $size[0])), max(1, (int) round((float) $size[1]))];
            }
        }

        return [null, null];
    }

    private static function fail(string $file, string $message): never
    {
        throw CompileError::at(Code::BadImage, $file, 1, $message);
    }
}
