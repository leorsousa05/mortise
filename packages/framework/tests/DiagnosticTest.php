<?php
namespace Mortise\Tests;

use Mortise\Code;
use Mortise\CompileError;
use PHPUnit\Framework\TestCase;

final class DiagnosticTest extends TestCase
{
    public function testJsonHasExactlyTheSpecShape(): void
    {
        $error = CompileError::at(Code::UnclosedBlock, 'src/pages/index.mor', 4, 'Unclosed <Server>');
        $this->assertSame(
            ['code', 'file', 'line', 'message', 'fix'],
            array_keys(json_decode(json_encode($error->diagnostic), true))
        );
        $this->assertSame('src/pages/index.mor:4: Unclosed <Server>', $error->getMessage());
    }

    public function testEveryCodeHasAFix(): void
    {
        foreach (Code::cases() as $code) {
            $this->assertNotSame('', $code->fix(), $code->name);
        }
    }
}
