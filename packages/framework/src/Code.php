<?php
namespace Mortise;

/** Every error the framework reports, each with the fix an agent should apply. */
enum Code: string
{
    case UnclosedBlock = 'E001';
    case DuplicateBlock = 'E002';
    case ServerSyntax = 'E003';
    case Superglobal = 'E004';
    case ReservedName = 'E005';
    case BadExpression = 'E006';
    case BadMarkup = 'E007';
    case ForbiddenExpression = 'E008';
    case UnsafeUrl = 'E009';
    case BadAttribute = 'E010';

    public function fix(): string
    {
        return match ($this) {
            self::UnclosedBlock => 'Add the closing tag; </style> and </client> must end the block.',
            self::DuplicateBlock => 'Merge both into one block.',
            self::ServerSyntax => 'Only prop, state, layout, dynamic and functions are allowed in <server>.',
            self::Superglobal => 'Use request() instead of PHP superglobals.',
            self::ReservedName => 'Rename it.',
            self::BadExpression => 'Write one PHP expression inside {}, without ";" or comments.',
            self::BadMarkup => 'Close every tag and {#...} block in the order it was opened.',
            self::ForbiddenExpression => 'Keep this value static, or move the behaviour to <client> or <style>.',
            self::UnsafeUrl => 'Use http, https, mailto, tel or a relative URL.',
            self::BadAttribute => 'Use each plain attribute name once.',
        };
    }
}
