<?php
require getcwd() . '/vendor/autoload.php';
use Djot\Test\Differential\{Fixtures, MarkdownGfmDifferential as M};
$corpus = Fixtures::read(M::CORPUS); unset($corpus['_reader']);
$f = M::failures($corpus); $n=0; $out=[];
foreach ($f as $id=>$r) {
  $ragged = false;
  if (preg_match_all('#<table>(.*?)</table>#', $r['expected'], $tm)) foreach ($tm[1] as $t) { preg_match_all('#<tr>(.*?)</tr>#', $t, $rows); $w = array_map(fn($x)=>preg_match_all('#<t[hd]#',$x), $rows[1]); if (count(array_unique($w))>1) $ragged=true; }
  if ($ragged) { $n++; continue; }
  $out[] = "DJ : ".str_replace("\n",'⏎',trim($r['djot']))."\nMD : ".str_replace("\n",'⏎',trim($r['markdown']))."\nEXP: ".$r['expected']."\nACT: ".$r['actual'];
}
echo "ragged: $n, other: ", count($out), "\n", implode("\n", array_slice($out, 0, (int)($argv[1]??30))), "\n";
