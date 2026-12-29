<?php
require $argv[1] . '/vendor/autoload.php';
$out = [];
foreach (json_decode(file_get_contents($argv[2]), true) as $c) {
    $out[] = (new \Djot\DjotConverter())->convert($c);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
