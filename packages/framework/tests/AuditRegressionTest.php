<?php
namespace Mortise\Tests;

use Mortise\Compiler\Emitter;
use Mortise\Compiler\MarkupParser;
use PHPUnit\Framework\TestCase;

final class AuditRegressionTest extends TestCase
{
    private static function compile(string $markup): string
    {
        return Emitter::emit(MarkupParser::parse($markup, 'a.mortise'), 'a.mortise');
    }

    private static function lineOf(string $markup, string $needle): int
    {
        foreach (explode("\n", self::compile($markup)) as $i => $line) {
            if (str_contains($line, $needle)) {
                return $i + 1;
            }
        }

        return 0;
    }

    public function testStatementsSitOnTheLineOfTheirCode(): void
    {
        $this->assertSame(3, self::lineOf("{#if \$a}\nx\n{:else if \$second}y{/if}", '$second'));
        $this->assertSame(4, self::lineOf("{\n\n\n\$deep}", '$deep'));
        $this->assertSame(2, self::lineOf("{#if\n\$cond}{/if}", '$cond'));
    }

    public function testFalseAriaStateIsPrinted(): void
    {
        ob_start();
        eval('?>' . self::compile('<b aria-expanded={false} aria-label={null} hidden={false}></b>'));
        $this->assertSame('<b aria-expanded="false"></b>', ob_get_clean());
    }

    public function testOddlyCasedVoidTagKeepsItsClosingTag(): void
    {
        $this->assertStringContainsString("'</bR>'", self::compile('<bR>x</bR>'));
    }
}
