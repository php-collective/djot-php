<?php
require getcwd() . '/vendor/autoload.php';
use Djot\Test\Differential\{Fixtures, MarkdownGfmDifferential as M};
$corpus = Fixtures::read(M::CORPUS); unset($corpus['_reader']);
$f = M::failures($corpus); $re = $argv[1] ?? '/./'; $i=0;
foreach ($f as $id=>$r) { if (!preg_match($re, $r['djot'])) continue; if ($i++>=(int)($argv[2]??10)) break; echo "DJ : ", str_replace("\n",'⏎',trim($r['djot'])), "\nMD : ", str_replace("\n",'⏎',trim($r['markdown'])), "\nEXP: ", $r['expected'], "\nACT: ", $r['actual'], "\n"; }
