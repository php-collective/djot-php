<?php require $argv[1].'/vendor/autoload.php'; echo (new \Djot\DjotConverter())->convert($argv[2]);
