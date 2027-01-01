<?php
namespace Mortise\Tests;

use Mortise\CompileError;
use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Runtime\Islands;
use Mortise\Runtime\Renderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IslandTest extends TestCase
{
    private const JS = "<Client>\nexport function mount(el, { data }) {}\n</Client>\n";
    private const MENU = "<Server>\n  prop string \$label = 'menu';\n  state string \$secret = 'hidden';\n"
        . "  function clientData(): array { return ['label' => \$this->label]; }\n</Server>\n"
        . "<nav><slot />{\$label}</nav>\n" . self::JS;

    private static int $run = 0;

    private static function render(string $page, array $components = ['Menu' => self::MENU]): string
    {
        $map = new ComponentMap('I' . ++self::$run . '_');
        foreach ($components as $name => $source) {
            $map->add($name, "$name.mor", $source);
        }
        $compiler = new Compiler($map);
        $file = tempnam(sys_get_temp_dir(), 'island');
        $sources = [$map->className('Page') => ['Page', $page], $map->className('Layout') => ['Layout', '<html><head></head><body><slot /></body></html>']];
        foreach ($components as $name => $source) {
            $sources[$map->className($name)] = [$name, $source];
        }
        foreach ($sources as $class => [$name, $source]) {
            file_put_contents($file, $compiler->compile($source, "$name.mor", $class, $name === 'Page'));
            require $file;
        }
        unlink($file);

        return (new Renderer())->page($map->className('Page'), $map->className('Layout'));
    }

    public function testIslandRootCarriesOnlyWhatClientDataReturns(): void
    {
        $out = self::render('<Menu label={\'"><x>\'} /><Menu client="idle" /><Menu client="load"><b>in</b></Menu>');

        $url = Compiler::island(self::MENU, 'Menu.mor')['url'];
        $this->assertMatchesRegularExpression('~^/_mortise/menu-[0-9a-f]{10}\.js$~', $url);
        $this->assertStringContainsString("<nav data-island=\"$url\" data-when=\"visible\" data-props=\"{&quot;label&quot;:&quot;\\&quot;&gt;&lt;x&gt;&quot;}\">", $out);
        $this->assertStringContainsString('data-when="idle"', $out);
        $this->assertStringContainsString('data-when="load"', $out);
        $this->assertStringNotContainsString('hidden', $out);
        $runtime = '<script type="module" src="' . Islands::runtimeUrl() . '"></script></head>';
        $this->assertSame(1, substr_count($out, $runtime));
    }

    public function testNoIslandMeansNoScript(): void
    {
        $this->assertStringNotContainsString('<script', self::render('<p></p>'));
    }

    public function testNoClientDataIsAnEmptyObject(): void
    {
        $out = self::render('<Dot />', ['Dot' => '<i></i>' . "\n" . self::JS]);
        $this->assertStringContainsString('data-props="{}"', $out);
    }

    public function testRuntimeIsSmall(): void
    {
        $this->assertLessThan(3072, strlen(gzencode(Islands::runtimeSource(), 9)));
    }

    public static function invalid(): array
    {
        return [
            'two roots' => ['<i></i><i></i>' . "\n" . self::JS, 'E015'],
            'text beside the root' => ['a<i></i>' . "\n" . self::JS, 'E015'],
            'block as root' => ['{#if true}<i></i>{/if}' . "\n" . self::JS, 'E015'],
            'no markup' => [self::JS, 'E015'],
            'no mount' => ["<i></i>\n<Client>\nfunction mount() {}\n</Client>\n", 'E015'],
        ];
    }

    #[DataProvider('invalid')]
    public function testRejectsIsland(string $source, string $code): void
    {
        $this->assertFails(fn () => self::render('<p></p>', ['Bad' => $source]), $code);
    }

    public static function mounts(): array
    {
        return array_map(fn ($js) => [$js], [
            'export function mount(el) {}', 'export async function mount(el) {}', 'export const mount = (el) => {};',
            'export const d = Number(1), mount = () => {};', "function m() {}\nexport { m as mount };",
            'function mount() {} export { mount, mount as other };', "import x from '/a.js'; export function mount() {}",
        ]);
    }

    #[DataProvider('mounts')]
    public function testAcceptsEveryWayToExportMount(string $js): void
    {
        $this->assertNotNull(Compiler::island("<i></i>\n<Client>\n$js\n</Client>\n", 'a.mor'));
    }

    public static function noMount(): array
    {
        return array_map(fn ($js) => [$js], [
            '// export function mount() {}', "/*\nexport function mount() {}\n*/", 'export default function mount() {}',
            'function mount() {} export { mount as start };', 'export class A { mount() {} }',
            "export const x = 1\nfunction mount() {}",
        ]);
    }

    #[DataProvider('noMount')]
    public function testRejectsAModuleWithoutAMountExport(string $js): void
    {
        $this->assertFails(fn () => Compiler::island("<i></i>\n<Client>\n$js\n</Client>\n", 'a.mor'), 'E015');
    }

    public function testRootCannotSetTheRuntimeAttributes(): void
    {
        $this->assertFails(fn () => self::render('<p></p>', ['Bad' => '<i data-props="x"></i>' . "\n" . self::JS]), 'E010');
    }

    public function testRejectsBadClientAttribute(): void
    {
        $this->assertFails(fn () => self::render('<Menu client="hover" />'), 'E015');
        $this->assertFails(fn () => self::render('<Menu client={1} />'), 'E015');
        $this->assertFails(fn () => self::render('<Box client="load" />', ['Box' => '<i></i>']), 'E015');
    }

    private function assertFails(callable $run, string $code): void
    {
        try {
            $run();
            $this->fail('compiled');
        } catch (CompileError $e) {
            $this->assertSame($code, $e->diagnostic->code, $e->getMessage());
        }
    }
}
