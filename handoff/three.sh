in=$(printf '%b' "$1")
m=$(printf '%s\n' "$in" | php -r 'require "/tmp/djot-php-lists-master/vendor/autoload.php"; echo (new Djot\DjotConverter())->convert(stream_get_contents(STDIN));')
b=$(printf '%s\n' "$in" | php php.php)
j=$(printf '%s\n' "$in" | node js.js)
echo "### $1  master==js:$([ "$m" == "$j" ] && echo y || echo n) pr==js:$([ "$b" == "$j" ] && echo y || echo n)"
