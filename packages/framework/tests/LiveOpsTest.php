<?php
namespace Mortise\Tests;

use Mortise\Live\Ops;
use Mortise\Live\Parser;
use Mortise\Live\ToPhp;
use Mortise\Runtime\Escape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The same cases run in JavaScript: tests/js/parity.test.js. */
final class LiveOpsTest extends TestCase
{
    public static function cases(): array
    {
        $cases = [];
        foreach (json_decode(file_get_contents(__DIR__ . '/fixtures/live-cases.json'), flags: JSON_THROW_ON_ERROR) as $i => $case) {
            $cases["$i " . ($case->url ?? $case->code)] = [$case];
        }

        return $cases;
    }

    #[DataProvider('cases')]
    public function testCase(\stdClass $case): void
    {
        if (isset($case->url)) {
            $this->assertSame($case->expect, Escape::safeUrl($case->url) ? 'true' : 'false');

            return;
        }
        $language = $case->language ?? 'en';
        $code = isset($case->do) ? ToPhp::statements(Parser::statements($case->do, 'a.mor', 1), $language) : '';
        $code .= 'return \\' . Ops::class . '::print(' . ToPhp::expression(Parser::expression($case->code, 'a.mor', 1), $language) . ');';
        $run = static function (array $values, string $code): string {
            extract($values, EXTR_PREFIX_ALL, 'l');

            return eval($code);
        };

        $this->assertSame($case->expect, $run(get_object_vars($case->values ?? new \stdClass()), $code));
    }

    public function testAnActionCallIsAFunctionCall(): void
    {
        $this->assertSame('$a_add($l_id);', trim(ToPhp::statements(Parser::statements('add(id)', 'a.mor', 1))));
    }

    public function testBothHaveTheSameCaseTable(): void
    {
        $js = file_get_contents(__DIR__ . '/../resources/live/ops.js');
        $this->assertStringContainsString("'" . Ops::LOWER . "'", $js);
        $this->assertStringContainsString("'" . Ops::UPPER . "'", $js);
        $this->assertSame(preg_match_all('/./u', Ops::LOWER), preg_match_all('/./u', Ops::UPPER));
    }
}
