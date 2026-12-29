<?php
require $argv[1].'/vendor/autoload.php';
$n=(int)$argv[2];
$s=''; for($d=0;$d<$n;$d++){ $s.=str_repeat('  ',$d)."- x$d\n\n"; }
$s.=str_repeat('  ',$n)."deep para\n";
for($d=$n-1;$d>=0;$d--){ $s.=str_repeat('  ',$d)."lazy$d\n"; }
$t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("list n=%d %.3fs pbmiss=%d pblines=%d fnl=%d fnlmiss=%d\n",$n,microtime(true)-$t,$GLOBALS['pbmiss']??0,$GLOBALS['pblines']??0,$GLOBALS['fnl']??0,$GLOBALS['fnlmiss']??0);
