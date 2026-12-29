<?php
require $argv[1].'/vendor/autoload.php';
$s=''; for($d=0;$d<20;$d++){ $s.=str_repeat('  ',$d)."- x\n\n"; }
$s.=str_repeat(str_repeat('  ',20)."- a\n",1000)."lazy\n";
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("nested1000 %.3fs mem %.1fMB\n",microtime(true)-$t, memory_get_peak_usage()/1e6);
$s=''; for($k=0;$k<600;$k++){ $s.=str_repeat(' ',$k%40)."```php\n".str_repeat(' ',$k%40)."echo 1;\n".str_repeat(' ',$k%40)."```\n\n"; }
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("fences %.3fs mem %.1fMB\n",microtime(true)-$t, memory_get_peak_usage()/1e6);
