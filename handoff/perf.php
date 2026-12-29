<?php
require $argv[1].'/vendor/autoload.php';
$inputs = [
 'flat' => str_repeat("- x\n\n  - a\nlazy\n", 2000),
 'dd' => ": t\n\n" . str_repeat("  - a\nlazy\n", 2000),
 'alt' => "- x\n\n" . str_repeat("  - a\nlazy\n  more\n", 1500),
 'deep' => (function(){ $s=''; for($d=0;$d<40;$d++){ $s.=str_repeat('  ',$d)."- x\n\n"; } return $s."lazy\n"; })(),
 'deepdd' => (function(){ $s=''; for($d=0;$d<20;$d++){ $s.=str_repeat('  ',$d).": t\n\n"; } return $s.str_repeat('  ',20)."- a\nlazy\n"; })(),
 'deeplazy' => (function(){ $s=''; for($d=0;$d<40;$d++){ $s.=str_repeat('  ',$d)."- x\n\n"; } return $s.str_repeat("lazy\n".str_repeat('  ',39)."  y\n", 200); })(),
];
foreach ($inputs as $k=>$in){ $t=microtime(true); (new Djot\DjotConverter())->convert($in); printf("%-9s %.3fs\n",$k,microtime(true)-$t);}
