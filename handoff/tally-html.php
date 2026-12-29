<?php
require '/tmp/djot-php-harness/vendor/autoload.php';
use Djot\Test\Differential\HtmlRoundTripDifferential as H;
$cases = H::cases(); $f = (new H())->failures();
$feat = ['title=' => '/ title="/', 'paren-href' => '/(href|src)="[^"]*[()]/', 'backslash-href' => '/(href|src)="[^"]*\\\\/', 'dotted-attr' => '/(id|class)="[^"]*[.:]/','attr-any'=>'/<(p|ul|ol|table|dl) (id|class)=/', 'code-blank' => '/<code>[^<]*\n\n/', 'code-nl' => '/<code>[^<]*\n/', 'q' => '/<q>/', 'abbr' => '/<abbr/', 'br' => '/<br>/', 'note' => '/doc-noteref/', 'pipe-start' => '/>\|/', 'li-class' => '/<li class/', 'span' => '/<span/', 'img' => '/<img/', 'single'=>'/<li( class="[^"]*")?>\n<p>.*<\/p>\n<p>x<\/p>/s'];
$pass = array_diff_key($cases, $f);
foreach ($feat as $n => $re) { $a = count(preg_grep($re, $cases)); $b = count(preg_grep($re, array_column($f, 'html'))); printf("%-15s %4d/%4d fail\n", $n, $b, $a); }
// cases with none of the features
$plain = 0; $pf = [];
foreach ($f as $id => $r) { $hit=false; foreach ($feat as $re) if (preg_match($re, $r['html'])) {$hit=true;break;} if (!$hit) $pf[$id]=$r; }
echo "failing w/o tracked feature: ", count($pf), "\n";
$i=0; foreach ($pf as $id=>$r) { if ($i++>=25) break; echo str_replace("\n",'⏎',trim($r['html'])), "\n   DJ: ", str_replace("\n",'⏎',trim($r['djot'])), "\n   ACT: ", $r['actual'], "\n"; }
