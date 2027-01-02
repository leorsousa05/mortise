<?php
namespace Mortise\Tests;

use Mortise\Build\Files;
use Mortise\Build\Builder;

/** What works while writing the site must work, and only that must show, once it is published. */
final class PublishingTest extends SiteTestCase
{
    private function jpeg(string $file): void
    {
        $this->write([$file => '']);
        $image = imagecreatetruecolor(800, 600);
        imagejpeg($image, "{$this->root}/$file");
    }

    public function testHiddenPicturesAreNotPublished(): void
    {
        $this->jpeg('public/.private/secret.jpg');
        $this->write(['public/._photo.jpg' => 'what macOS leaves beside a file']);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertSame([], glob("{$this->root}/dist/public/_mortise/img/*"));
    }

    public function testDataIsPublishedWithTheCodeThatReadsIt(): void
    {
        $this->write(['data/items.json' => '["a"]', 'data/.env' => 'KEY=1']);
        $this->assertSame([], (new Builder($this->root))->build());
        $this->assertFileDoesNotExist("{$this->root}/dist/private/data/.env");
        $this->assertFileExists("{$this->root}/dist/private/data/items.json");
        $this->assertFileDoesNotExist("{$this->root}/dist/public/data/items.json");
    }

    public function testHiddenFilesBesideTheCodeAreNotPublished(): void
    {
        $this->write(['config/.env' => 'KEY=1', 'src/app/.env.local' => 'KEY=1', 'src/app/.cache/a.php' => '<?php', 'src/app/Shop.php' => '<?php final class Shop {}']);
        $this->write(['.env' => 'KEY=1']);
        symlink("{$this->root}/.env", "{$this->root}/config/local.php");
        $this->assertSame([], (new Builder($this->root))->build());
        $private = "{$this->root}/dist/private";
        $this->assertFileDoesNotExist("$private/config/local.php");
        $this->assertFileExists("$private/config/site.php");
        $this->assertFileExists("$private/src/app/Shop.php");
        foreach (['config/.env', 'src/app/.env.local', 'src/app/.cache/a.php'] as $hidden) {
            $this->assertFileDoesNotExist("$private/$hidden");
        }
    }

    public function testAFileInPublicCannotTakeThePlaceOfAPage(): void
    {
        $this->write(['public/index.html' => 'old home']);
        $files = array_map(fn ($d) => $d->file, (new Builder($this->root))->check());
        $this->assertSame(['public/index.html'], array_values(array_intersect($files, ['public/index.html'])));
    }

    public function testABrokenPictureIsNamedWithItsFolder(): void
    {
        $this->write(['public/img/x.jpg' => 'not a picture']);
        $files = array_map(fn ($d) => $d->file, (new Builder($this->root))->check());
        $this->assertContains('public/img/x.jpg', $files);
    }

    public function testRootAddressesInCssGetTheFolderOfTheSite(): void
    {
        $this->write([
            'config/site.php' => "<?php return ['url' => 'https://x.example/project', 'name' => 'X'];",
            'public/a.css' => "i { background: url(/project/done.svg); }\na { background: url(/bg.svg); }\nb { background: url(//cdn.example/x.png) }",
        ]);
        (new Builder($this->root, true))->build();
        $css = file_get_contents("{$this->root}/dist/public/a.css");
        $this->assertStringContainsString('url(/project/bg.svg)', $css);
        $this->assertStringContainsString('url(/project/done.svg)', $css);
        $this->assertStringContainsString('url(//cdn.example/x.png)', $css);
    }

    public function testRenderAnswersForAFileInPublic(): void
    {
        $this->write(['public/site.css' => 'a { color: red }', 'public/.env' => 'KEY=1']);
        $render = fn (string $path) => (new Builder($this->root))->answer($path);
        $this->assertSame([200, 'a { color: red }'], [$render('/site.css')['status'], $render('/site.css')['body']]);
        $this->assertSame(404, $render('/.env')['status']);
        $this->assertStringContainsString('mortise build', $render('/sitemap.xml')['problems'][0]->message);
    }

    public function testASecondRunWaitsForTheFirst(): void
    {
        mkdir("{$this->root}/.mortise-cache");
        $holder = "\$f = fopen('{$this->root}/.mortise-cache/lock', 'c'); flock(\$f, LOCK_EX); echo \"held\\n\"; usleep(700000);";
        $process = proc_open([PHP_BINARY, '-r', $holder], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("held\n", fgets($pipes[1]));
        $problems = (new Builder($this->root))->check();
        proc_close($process);
        $this->assertSame([], array_values(array_filter($problems, fn ($d) => $d->code[0] === 'E')));
    }

    /** Composer links a local package with a junction on Windows, which is_link() does not see. */
    private function junction(string $target, string $link): void
    {
        is_dir(dirname("{$this->root}/$link")) || mkdir(dirname("{$this->root}/$link"), 0777, true);
        if (PHP_OS_FAMILY !== 'Windows') {
            symlink("{$this->root}/$target", "{$this->root}/$link");

            return;
        }
        $windows = fn (string $path) => escapeshellarg(str_replace('/', '\\', "{$this->root}/$path"));
        exec("mklink /J {$windows($link)} {$windows($target)}", $output, $status);
        $this->assertSame(0, $status);
    }

    public function testALinkedPackageShipsOnlyWhatItRuns(): void
    {
        $this->write([
            'pkg/src/A.php' => '<?php', 'pkg/.env' => 'KEY=1', 'pkg/tests/T.php' => '<?php',
            'pkg/src/.env' => 'KEY=1', 'pkg/src/tests/T.php' => '<?php', 'pkg/views/vendor/a.php' => '<?php',
        ]);
        $this->junction('pkg', 'vendor/acme/pkg');
        $this->assertSame([], (new Builder($this->root))->build());
        $package = "{$this->root}/dist/private/vendor/acme/pkg";
        $this->assertFileExists("$package/src/A.php");
        $this->assertFileDoesNotExist("$package/.env");
        $this->assertFileDoesNotExist("$package/tests/T.php");
        $this->assertFileDoesNotExist("$package/src/.env");
        $this->assertFileDoesNotExist("$package/src/tests/T.php");
        // Only at the top is "vendor" the package's own dependencies.
        $this->assertFileExists("$package/views/vendor/a.php");
    }

    public function testDeletingAFolderKeepsWhatItsLinksPointTo(): void
    {
        $this->write(['kept/a.txt' => 'a']);
        $this->junction('kept', 'gone/link');
        Files::delete("{$this->root}/gone");
        $this->assertDirectoryDoesNotExist("{$this->root}/gone");
        $this->assertFileExists("{$this->root}/kept/a.txt");
    }
}
