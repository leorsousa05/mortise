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
    case UnknownComponent = 'E011';
    case BadProp = 'E012';
    case UnknownVariable = 'E013';
    case BadStyle = 'E014';
    case BadClient = 'E015';
    case BadImage = 'E016';
    case Build = 'E017';
    case PageHead = 'E018';
    case MissingAlt = 'E019';
    case BrokenLink = 'E020';
    case DuplicateKeyframes = 'E021';
    case UnsetState = 'E022';
    case MissingFunction = 'E023';
    case BadFact = 'E024';
    case DuplicateTitle = 'E025';
    case PageLanguage = 'E026';
    case BadJsonLd = 'E027';
    case MissingModule = 'E028';
    case NotStatic = 'E029';
    case NoSlot = 'E030';
    case UnusedFunction = 'E031';
    case PageFailed = 'E032';
    case LiveSyntax = 'E033';
    case LiveType = 'E034';
    case TestFailed = 'E035';
    case BrokenByUse = 'E036';
    case OutsideSource = 'E037';
    /** A code starting with W is a warning. */
    case NoSample = 'W001';
    case DuplicateDescription = 'W002';
    case NoSharePicture = 'W003';
    case HiddenQuestion = 'W004';
    case NoSiteName = 'W005';
    case HiddenContent = 'W006';
    case MailNotIgnored = 'W007';

    public function fix(): string
    {
        return match ($this) {
            self::UnclosedBlock => 'Add the closing tag; </style> and </Client> must end the block.',
            self::DuplicateBlock => 'Merge both into one block.',
            self::ServerSyntax => 'Only prop, state, layout, dynamic and functions are allowed in <Server>.',
            self::Superglobal => 'Use request() instead of PHP superglobals.',
            self::ReservedName => 'Rename it.',
            self::BadExpression => 'Write one PHP expression inside {}, without ";" or comments.',
            self::BadMarkup => 'Close every tag and {#...} block in the order it was opened.',
            self::ForbiddenExpression => 'Keep this value static, or move the behaviour to <Client> or <style>.',
            self::UnsafeUrl => 'Use http, https, mailto, tel or a relative URL.',
            self::BadAttribute => 'Use each plain attribute name once.',
            self::OutsideSource => 'Use \\Mortise\\root(\'storage/...\'): a path from the top of the project.',
            self::UnknownComponent => 'Create src/components/<Name>.mor, or use a lower-case HTML tag.',
            self::BadProp => 'Pass exactly the props the component declares; use {} for values that are not text.',
            self::PageHead => 'Set $head->title() and $head->description() in the page\'s head(), and write no <title> in the layout.',
            self::MissingAlt => 'Add alt="..." saying what the picture shows, or alt="" if it is decoration.',
            self::BrokenLink => 'Point it at a page or at a file in public/.',
            self::DuplicateKeyframes => 'Rename one: @keyframes names are shared by the whole site.',
            self::UnsetState => 'Set it in load(), or give it a default.',
            self::MissingFunction => 'Fix the name, or install the PHP extension that has it (mb_* is mbstring, image* is gd).',
            self::BadFact => 'Pass the real value in the form docs/mortise/LANGUAGE.md shows. If you do not know it, ask; leave the call out until then.',
            self::DuplicateTitle => 'Give each page its own title that says what is on it.',
            self::DuplicateDescription => 'Write one sentence for each page about what that page offers.',
            self::PageLanguage => 'Write the language of the text on <html lang="..."> in the layout, the same as \'language\' in config/site.php.',
            self::BadJsonLd => 'Give each entry \'@context\' => \'https://schema.org\' and an \'@type\'.',
            self::NoSlot => 'Put <slot /> where the page belongs.',
            self::UnusedFunction => 'Call it, remove it, or give it the name of a hook: load, head, submit, paths, sample, layoutProps, clientData.',
            self::PageFailed => 'Fix the line named here; submit() must end in redirect() or invalid().',
            self::NotStatic => 'Remove "dynamic;" and submit(), or build without --static and use a host with PHP.',
            self::MissingModule => 'Create that file in src/client/, or correct the name; write it in full, without src/, as in \'client/money.js\'.',
            self::NoSharePicture => 'Ask the user for a picture (1200 x 630 works well), put it in public/ and set \'image\' in config/site.php. Do not make one up.',
            self::HiddenQuestion => 'Print every faq() question on the page, with its answer.',
            self::NoSiteName => 'Add \'name\' => ... to config/site.php. Ask the user if you do not know it.',
            self::LiveSyntax => 'Change that line as the message says. "vendor/bin/mortise guide live" prints the whole live language.',
            self::LiveType => 'Make the types match the declared shapes; the message names what to write.',
            self::TestFailed => 'Make the component and the test agree, then run it again',
            self::BrokenByUse => 'Change the component so that these steps work; to replay them, save these lines as tests/replay.test and run vendor/bin/mortise test tests/replay.test',
            self::HiddenContent => 'Search engines do not see what {#if} leaves out: use hidden={…} on the element, which keeps it in the page.',
            self::MailNotIgnored => 'Add the line /config/mail.php to .gitignore: the file holds a password.',
            self::NoSample => 'Add static function sample(): array with one value per [parameter], so check can render the page.',
            self::Build => 'Fix the file named here and build again.',
            self::BadImage => 'Put a valid JPEG, PNG, WebP, GIF or SVG in public/, at most 60 megapixels.',
            self::BadClient => 'Write valid JavaScript that exports mount(), give the markup one HTML element, and use client="load|idle|visible".',
            self::BadStyle => 'Write plain CSS rules; put global or imported CSS in a file in public/.',
            self::UnknownVariable => 'Declare it as a prop or state in <Server>, or fix the spelling.',
        };
    }
}
