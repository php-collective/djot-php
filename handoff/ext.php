<?php
require $argv[1] . '/vendor/autoload.php';
$c = new Djot\DjotConverter();
$c->addExtension(new Djot\Extension\LineBlockDivExtension());
echo $c->convert("- x\n\n  ::: |\n  verse\n\n  - item\n  ---\nlazy\n  :::\n");
