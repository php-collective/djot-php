<?php
// usage: php batch.php <repo> <in.json> <out.json>
require $argv[1] . '/vendor/autoload.php';
$cases = json_decode(file_get_contents($argv[2]), true);
$out = [];
foreach ($cases as $c) {
    try { $out[] = (new Djot\DjotConverter())->convert($c); }
    catch (Throwable $e) { $out[] = 'EXC: ' . get_class($e) . ' ' . $e->getMessage(); }
}
file_put_contents($argv[3], json_encode($out, JSON_UNESCAPED_UNICODE));
