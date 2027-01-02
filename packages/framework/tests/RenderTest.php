<?php
namespace Mortise\Tests;

/** "mortise render": what one address answers, without a server. */
final class RenderTest extends SiteTestCase
{
    private const FORM = <<<'M'
        <Server>
        dynamic;
        function submit(Request $request): void
        {
            if ($request->input('name') === '') {
                invalid(['name' => 'Your name is missing']);
            }
            redirect('/thanks?for=' . $request->input('name'));
        }
        function head(Head $head): void { $head->title('F'); $head->description('F.'); }
        </Server>
        {#if isset($errors['name'])}<p>{$errors['name']}</p>{/if}<p>q={request()->param('q')}</p>
        <form method="post"><input name="name" aria-label="Name"></form>
        M;

    /** @return array{status: ?int, location: ?string, body: string, problems: list<\Mortise\Diagnostic>} */
    private function answer(string $address, ?array $post = null): array
    {
        return (new \Mortise\Build\Builder($this->root))->answer($address, $post);
    }

    public function testAPageAnswersWithItsHtml(): void
    {
        $this->write(['src/pages/f.mor' => self::FORM]);
        $answer = $this->answer('/f?q=rye+bread');
        $this->assertSame(200, $answer['status'], implode(' | ', array_map(fn ($d) => "{$d->file}:{$d->line} {$d->message}", $answer['problems'])));
        $this->assertStringContainsString('<p>q=rye bread</p>', $answer['body']);
        $this->assertSame([], $answer['problems']);
    }

    public function testAFormIsSubmitted(): void
    {
        $this->write(['src/pages/f.mor' => self::FORM]);
        $sent = $this->answer('/f', ['name' => 'Ann']);
        $this->assertSame([303, '/thanks?for=Ann'], [$sent['status'], $sent['location']]);
        $this->assertStringContainsString('Your name is missing', $this->answer('/f', ['name' => ''])['body']);
    }

    public function testAnAddressThatIsNotThereIs404(): void
    {
        $this->write(['src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\nstatic function paths(): array { return [['slug' => 'a']]; }\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>\n<p>{\$slug}</p>"]);
        $this->assertSame(200, $this->answer('/blog/a')['status']);
        $this->assertSame(404, $this->answer('/blog/b')['status']);
    }

    public function testAnErrorWhileRunningNamesTheSourceLine(): void
    {
        $this->write(['src/pages/f.mor' => "<Server>\ndynamic;\nstate int \$n = 0;\nfunction load(): void\n{\n    \$this->n = intdiv(1, 0);\n}\n</Server>\n<p>{\$n}</p>"]);
        $answer = $this->answer('/f');
        $this->assertSame(500, $answer['status']);
        [$problem] = $answer['problems'];
        $this->assertSame(['src/pages/f.mor', 6], [$problem->file, $problem->line]);
        $this->assertStringContainsString('DivisionByZeroError', $problem->message);
    }

    public function testASiteThatDoesNotCompileSaysWhy(): void
    {
        $this->write(['src/pages/f.mor' => "\n<Nope />"]);
        $answer = $this->answer('/f');
        $this->assertNull($answer['status']);
        $this->assertSame(['src/pages/f.mor', 2], [$answer['problems'][0]->file, $answer['problems'][0]->line]);
    }

    public function testAFailingPathsIsNotHidden(): void
    {
        $this->write(['src/pages/blog/[slug].mor' => "<Server>\nprop string \$slug;\nstatic function paths(): array { throw new \\RuntimeException('no posts'); }\nfunction head(Head \$head): void { \$head->title('T'); \$head->description('D'); }\n</Server>\n<p>{\$slug}</p>"]);
        [$problem] = $this->answer('/blog/a')['problems'];
        $this->assertSame('src/pages/blog/[slug].mor', $problem->file);
        $this->assertStringContainsString('no posts', $problem->message);
    }

    public function testAnErrorWithNoLineNamesThePageAndNoTempFolder(): void
    {
        $this->write(['src/pages/f.mor' => "<Server>dynamic; function submit(Request \$request): void {} function head(Head \$head): void { \$head->title('F'); \$head->description('F.'); }</Server>\n<p>x</p>"]);
        $this->assertSame('src/pages/f.mor', $this->answer('/f', [])['problems'][0]->file);

        $this->write(['src/pages/f.mor' => "<Server>dynamic; function take(int \$n): void {} function load(): void { \$this->take('a'); }</Server>\n<p>x</p>"]);
        $this->assertStringNotContainsString('dist.new', $this->answer('/f')['problems'][0]->message);
    }

    public function testAnEncodedSlashStaysPartOfTheAddress(): void
    {
        $this->write(['src/pages/a/b.mor' => self::HEAD . '<p>b</p>']);
        $this->assertSame(404, $this->answer('/a%2Fb')['status']);
    }

    public function testTheCommand(): void
    {
        $this->write(['src/pages/f.mor' => self::FORM]);
        $bin = var_export(dirname(__DIR__) . '/bin/mortise', true);
        $this->write(['run.php' => "<?php \$_composer_autoload_path = " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . "; require $bin;"]);
        $run = function (string ...$arguments): array {
            $process = proc_open([PHP_BINARY, 'run.php', 'render', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
            $out = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);

            return [proc_close($process), $out, $errors];
        };

        [$code, $out] = $run('/f', '--post', 'name=Ann', '--json');
        $this->assertSame(0, $code, $out);
        $this->assertSame(['status' => 303, 'location' => '/thanks?for=Ann', 'body' => '', 'problems' => []], json_decode($out, true));

        [$code, $out] = $run('/f', '--post=name=A=B');
        $this->assertSame([0, "303 /f\nLocation: /thanks?for=A=B\n"], [$code, $out]);

        [$code, $out] = $run('--json', '/f');
        $this->assertSame([0, 200], [$code, json_decode($out, true)['status'] ?? null]);
        [$code, , $errors] = $run('/f', '--psot', 'name=Ann');
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--psot', $errors);
        $this->write(['src/pages/x.mor' => "<Server>dynamic; function load(): void { exit; }</Server>\n<p>x</p>"]);
        [$code, $out] = $run('/x', '--json');
        $this->assertSame([1, ['status', 'location', 'body', 'problems']], [$code, array_keys(json_decode($out, true))]);

        [$code, , $errors] = $run('f');
        $this->assertSame(2, $code);
        $this->assertStringContainsString('render /', $errors);
    }
}
