<?php
require $argv[1].'/vendor/autoload.php';
foreach ([40, 80] as $n) {
  $s=''; for($k=0;$k<$n;$k++){ $p=str_repeat(' ',$k); $s.=$p."- a\n\n".$p." ---\noutside\n\n"; }
  $t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("list%d %.3fs\n",$n,microtime(true)-$t);
  $s=''; for($k=0;$k<$n;$k++){ $p=str_repeat(' ',$k); $s.=": t\n\n".$p."  - a\n".$p."  ---\noutside\n\n"; }
  $t=microtime(true); (new Djot\DjotConverter())->convert($s); printf("dd%d %.3fs\n",$n,microtime(true)-$t);
}
