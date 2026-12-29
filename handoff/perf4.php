<?php
require $argv[1].'/vendor/autoload.php';
$n=100;
$s=''; for($d=0;$d<$n;$d++){ $s.=str_repeat('  ',$d).": t$d\n\n"; }
$s.=str_repeat('  ',$n)."deep para\n";
for($d=$n-1;$d>=0;$d--){ $s.=str_repeat('  ',$d)."lazy$d\n"; }
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("dd %d bytes %.3fs\n",strlen($s),microtime(true)-$t);
$s=''; for($d=0;$d<$n;$d++){ $s.=str_repeat('  ',$d)."- x$d\n\n"; }
$s.=str_repeat('  ',$n)."deep para\n";
for($d=$n-1;$d>=0;$d--){ $s.=str_repeat('  ',$d)."lazy$d\n"; }
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("list %d bytes %.3fs\n",strlen($s),microtime(true)-$t);
