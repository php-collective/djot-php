<?php
require '/tmp/djot-php-lists/vendor/autoload.php';
$q = str_repeat('> ', 80);
$in = "- x\n" . str_repeat("  $q a\n", 250) . "lazy\n\n: t\n\n  ~~~\n  code\nafter\n";
$t = microtime(true);
$out = (new Djot\DjotConverter())->convert($in);
fwrite(STDERR, round(microtime(true)-$t,3)."s\n");
echo substr($out, -200);
