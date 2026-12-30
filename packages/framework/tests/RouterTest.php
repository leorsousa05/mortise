<?php
namespace Mortise\Tests;

use Mortise\Http\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private static function router(): Router
    {
        $router = new Router();
        foreach (['blog/[slug].mor', 'blog/new.mor', 'index.mor', 'blog/index.mor', 'contact.mor'] as $file) {
            $router->add(Router::pattern($file), $file);
        }

        return $router;
    }

    public static function paths(): array
    {
        return [
            ['/', 'index.mor', []],
            ['/contact', 'contact.mor', []],
            ['/blog', 'blog/index.mor', []],
            ['/blog/new', 'blog/new.mor', []],
            ['/blog/hello-1_x', 'blog/[slug].mor', ['slug' => 'hello-1_x']],
            ['/blog/caf%C3%A9', 'blog/[slug].mor', ['slug' => 'café']],
        ];
    }

    #[DataProvider('paths')]
    public function testMatches(string $path, string $value, array $params): void
    {
        $match = self::router()->match($path);
        $this->assertSame([$value, $params, null], [$match->value, $match->params, $match->redirect]);
    }

    public function testTrailingSlashRedirectsToTheOneForm(): void
    {
        $this->assertSame('/contact', self::router()->match('/contact/')->redirect);
        $this->assertSame('/blog/x', self::router()->match('/blog/x//')->redirect);
    }

    public static function unknown(): array
    {
        return array_map(fn ($p) => [$p], [
            '', 'contact', '/nope', '/index', '/blog/a.b', '/blog/..', '/blog/%2e%2e', '/blog/a%2Fb', '/blog/a%00', '/blog/%FF',
            '//evil.com/', '//contact', '/\\evil.com/', '/blog//x', '/blog/a b',
        ]);
    }

    #[DataProvider('unknown')]
    public function testRejects(string $path): void
    {
        $this->assertNull(self::router()->match($path));
    }

    public function testBrokenParameterPatternsAreAnError(): void
    {
        foreach (['d/[post-id].mor', 'a/[x]/[x].mor', 'a/b[x].mor', 'a/[1].mor'] as $file) {
            try {
                (new Router())->add(Router::pattern($file), 'x');
                $this->fail($file);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTwoPatternsForTheSameUrlsAreAnError(): void
    {
        $router = self::router();
        $this->expectException(\InvalidArgumentException::class);
        $router->add(Router::pattern('blog/[id].mor'), 'x');
    }
}
