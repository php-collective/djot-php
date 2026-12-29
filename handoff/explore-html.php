<?php
require '/tmp/djot-php-harness/vendor/autoload.php';
$f = (new Djot\Test\Differential\HtmlRoundTripDifferential())->failures();
echo count($f), " failures\n";
$i = 0; $skip = (int)($argv[2] ?? 0);
foreach ($f as $id => $r) { if ($i++ < $skip) continue; if ($i > $skip + (int)($argv[1] ?? 15)) break;
 echo "== $id\nIN : ", str_replace("\n", '⏎', trim($r['html'])), "\nDJ : ", str_replace("\n", '⏎', trim($r['djot'])), "\nACT: ", $r['actual'], "\n"; }
