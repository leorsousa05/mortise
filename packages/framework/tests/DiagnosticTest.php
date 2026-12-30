<?php
namespace Mortise\Tests;

use Mortise\Code;
use Mortise\CompileError;
use PHPUnit\Framework\TestCase;

final class DiagnosticTest extends TestCase
{
    public function testJsonHasExactlyTheSpecShape(): void
    {
        $error = CompileError::at(Code::UnclosedBlock, 'pages/index.mortise', 4, 'Unclosed <server>');
        $this->assertSame(
            ['code', 'file', 'line', 'message', 'fix'],
            array_keys(json_decode(json_encode($error->diagnostic), true))
        );
        $this->assertSame('pages/index.mortise:4: Unclosed <server>', $error->getMessage());
    }

    public function testEveryCodeHasAFix(): void
    {
        foreach (Code::cases() as $code) {
            $this->assertNotSame('', $code->fix(), $code->name);
        }
    }
}
