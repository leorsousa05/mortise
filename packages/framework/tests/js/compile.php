<?php
// Writes the JavaScript for each shared case, for parity.test.js.
require __DIR__ . '/../../vendor/autoload.php';

use Mortise\Live\Parser;
use Mortise\Live\ToJs;

$cases = json_decode(file_get_contents(__DIR__ . '/../fixtures/live-cases.json'), flags: JSON_THROW_ON_ERROR);
foreach ($cases as $case) {
    if (isset($case->url)) {
        continue;
    }
    $language = $case->language ?? 'en';
    $case->doJs = isset($case->do) ? ToJs::statements(Parser::statements($case->do, 'a.mor', 1), $language) : '';
    $case->codeJs = ToJs::expression(Parser::expression($case->code, 'a.mor', 1), $language);
}
echo json_encode($cases, JSON_THROW_ON_ERROR);
