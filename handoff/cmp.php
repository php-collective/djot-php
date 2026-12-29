<?php
// usage: php cmp.php <repo> <json-file>
require $argv[1] . '/vendor/autoload.php';
$cases = json_decode(file_get_contents($argv[2]), true);
foreach ($cases as $c) {
    $conv = new \Djot\DjotConverter(warnings: true);
    $html = $conv->convert($c);
    $w = array_map(fn($x) => $x->getLine() . ':' . $x->getColumn() . ' ' . $x->getMessage(), $conv->getWarnings());
    echo json_encode($c), "\n", $html, $w ? 'W: ' . implode(' | ', $w) . "\n" : '', "----\n";
}
