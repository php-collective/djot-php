<?php
require $argv[1].'/vendor/autoload.php';
$n=100;
$s=''; for($d=0;$d<$n;$d++){ $s.=str_repeat('  ',$d)."- x$d\n\n"; }
$s.=str_repeat('  ',$n)."text\n";
for($d=0;$d<$n;$d++){ $s.=str_repeat('  ',$d)."lazy$d\n"; }
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("staggered %d bytes %.3fs\n",strlen($s),microtime(true)-$t);
