#!/bin/bash
# usage: both.sh <djot-file>  -> prints djot-php and djot.js html
php -r 'require "/tmp/djot-php-h2dfix/vendor/autoload.php"; echo (new Djot\DjotConverter())->convert(file_get_contents($argv[1]));' "$1" | sed 's/^/php: /'
(cd /media/mark/data/work/git/djot.js && node -e 'const d=require("./lib/index.js");process.stdout.write(d.renderHTML(d.parse(require("fs").readFileSync(process.argv[1],"utf8"))))' "$1") | sed 's/^/js : /'
