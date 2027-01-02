<?php
// For live.test.js: compiles components from stdin ({name: {source, props}}), writes their modules
// into argv[1] and prints the HTML that PHP renders for each.
require __DIR__ . '/../../vendor/autoload.php';

use Mortise\Compiler\Compiler;
use Mortise\Compiler\ComponentMap;
use Mortise\Live\Emitter;
use Mortise\Runtime\Renderer;
use Mortise\Runtime\Islands;

$out = $argv[1];
foreach (['ops.js' => Emitter::opsSource(), 'live.js' => Emitter::runtimeSource(), 'fetch.js' => Emitter::fetchSource()] as $name => $code) {
    file_put_contents($out . '/' . basename(Islands::url($name, $code)), $code);
}
$all = json_decode(stream_get_contents(STDIN), true);
$map = new ComponentMap();
foreach ($all as $name => ['source' => $source]) {
    $map->add($name, "src/components/$name.mor", $source);
}
$pages = [];
foreach ($all as $name => ['source' => $source]) {
    $class = $map->className($name);
    $file = "src/components/$name.mor";
    file_put_contents("$out/$class.php", (new Compiler($map))->compile($source, $file, $class));
    require "$out/$class.php";
    // A plain component has none.
    if (!str_contains($source, '<Live>')) {
        continue;
    }
    $module = Compiler::island($source, $file, 'en', $map);
    file_put_contents($out . '/' . basename($module['url']), $module['code']);
}
foreach ($all as $name => ['props' => $props]) {
    // A component with a required prop is only shown inside another.
    if ($props !== null) {
        $module = Compiler::island($all[$name]['source'], "src/components/$name.mor", 'en', $map);
        $pages[$name] = ['html' => (new Renderer(null))->component($map->className($name), $props, ['default' => function () { echo '<i data-m="1">said</i><!--m:1-->'; }]), 'module' => basename($module['url'])];
    }
}
echo json_encode($pages);
