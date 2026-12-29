<?php
require $argv[1] . '/vendor/autoload.php';
$ch = $argv[2];
$s = '';
for ($k = 0; $k < 400; $k++) { $s .= str_repeat($ch, $k) . ($k % 2 ? '## h' : '# h') . "$k\n\n" . str_repeat('x', 150) . "\n\n"; }
(new \Djot\DjotConverter())->convert($s);
echo strlen($s), ' ', round(memory_get_peak_usage()/1e6,1), "MB\n";
