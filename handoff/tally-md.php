<?php
require getcwd() . '/vendor/autoload.php';
use Djot\Test\Differential\{Fixtures, MarkdownGfmDifferential as M};
$corpus = Fixtures::read(M::CORPUS); unset($corpus['_reader']);
$f = M::failures($corpus);
$feat = ['labels' => '/\[\^[^\]]+\] y\[\^/', 'title' => '/\{title=/', 'dest-bs' => '/\]\([^)]*\\\\/', 'autolink-bs' => '/<https:\/\/e\.x\/a\\\\\\\\>/', 'continued' => '/\]: y\n\n    /', 'cell' => '/^\|/m', 'listed-table' => '/  \| /', 'code-pad' => '/` x `|`  `  `/', 'pointy' => '/\(<u>\)|\(\/a<b\)|\(\/a>b\)/', 'paren-dest' => '/\]\([^)\s]*[()]/'];
foreach ($feat as $n => $re) { $a = count(preg_grep($re, array_column($corpus, 'djot'))); $b = count(preg_grep($re, array_column($f, 'djot'))); printf("%-14s %4d/%4d\n", $n, $b, $a); }
$pf = [];
foreach ($f as $id => $r) { $hit=false; foreach ($feat as $re) if (preg_match($re, $r['djot'])) {$hit=true;break;} if (!$hit) $pf[$id]=$r; }
echo "other: ", count($pf), "\n"; $i=0;
foreach ($pf as $id=>$r) { if ($i++>=(int)($argv[1]??20)) break; echo "DJ : ", str_replace("\n",'⏎',trim($r['djot'])), "\nMD : ", str_replace("\n",'⏎',trim($r['markdown'])), "\nEXP: ", $r['expected'], "\nACT: ", $r['actual'], "\n"; }
