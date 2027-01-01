<?php
namespace Mortise\Compiler;

final class Blocks
{
    public ?string $server = null;
    public int $serverLine = 0;
    public ?string $style = null;
    public int $styleLine = 0;
    public ?string $live = null;
    public int $liveLine = 0;
    public ?string $client = null;
    public int $clientLine = 0;
    /** The source with the blocks blanked out, so line numbers still match the file. */
    public string $markup = '';
}
