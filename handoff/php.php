<?php
require '/tmp/djot-php-lists/vendor/autoload.php';
$in = stream_get_contents(STDIN);
echo (new Djot\DjotConverter())->convert($in);
