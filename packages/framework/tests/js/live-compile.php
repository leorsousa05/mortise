<?php
// For live.test.js: compiles components from stdin ({name: {source, props}}), writes their modules
// into argv[1] and prints the HTML that PHP renders for each.
require __DIR__ . '/../../vendor/autoload.php';

use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Live\Emitter;
use Mortise\Runtime\Islands;

$out = $argv[1];
foreach (['ops.js' => Emitter::opsSource(), 'live.js' => Emitter::runtimeSource()] as $name => $code) {
    file_put_contents($out . '/' . basename(Islands::url($name, $code)), $code);
}
$pages = [];
$n = 0;
foreach (json_decode(stream_get_contents(STDIN), true) as $name => ['source' => $source, 'props' => $props]) {
    $class = 'Live' . ++$n;
    $file = "components/$name.mor";
    file_put_contents("$out/$class.php", (new Compiler(new ComponentMap()))->compile($source, $file, $class));
    require "$out/$class.php";
    $module = Compiler::island($source, $file);
    file_put_contents($out . '/' . basename($module['url']), $module['code']);
    ob_start();
    (new $class($props))->__render();
    $pages[$name] = ['html' => ob_get_clean(), 'module' => basename($module['url'])];
}
echo json_encode($pages);
