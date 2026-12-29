<?php
// usage: php php-batch.php <checkout> <in.json> <out.json>
require $argv[1] . '/vendor/autoload.php';
$in = json_decode(file_get_contents($argv[2]), true);
$out = [];
foreach ($in as $s) {
    try {
        $out[] = (new \Djot\DjotConverter())->convert($s);
    } catch (\Throwable $e) {
        $out[] = 'EXC: ' . get_class($e) . ': ' . $e->getMessage();
    }
}
file_put_contents($argv[3], json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
