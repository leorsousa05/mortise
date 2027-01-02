<?php
namespace Mortise\Runtime;

use Mortise\Http\Request;

/** What request() returns. Null while a static page renders, so it cannot read a visitor's data. */
final class Context
{
    public static ?Request $request = null;

    /** What root() starts from. */
    public static ?string $root = null;

    /** Where root('storage') leads in "mortise test", in place of the project's own. */
    public static ?string $storage = null;

    /** Whether mail() really sends: only on a built site. */
    public static bool $sends = false;
}
