<?php
require $argv[1] . '/vendor/autoload.php';
foreach ([2000, 8000, 32000] as $n) {
    $cells = '';
    for ($k = 0; $k < $n; $k++) { $cells .= " _c{$k}_ |"; }
    $src = '|' . $cells . "\n";
    $best = INF;
    for ($r = 0; $r < 3; $r++) {
        $t = hrtime(true);
        (new \Djot\DjotConverter(warnings: true))->convert($src);
        $best = min($best, (hrtime(true) - $t) / 1e6);
    }
    printf("%6d cells  %8.1f ms\n", $n, $best);
}
