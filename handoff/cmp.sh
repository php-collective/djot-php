#!/bin/bash
# usage: cmp.sh 'input with \n escapes'
in=$(printf '%b' "$1")
a=$(printf '%s\n' "$in" | php /tmp/claude-1000/s/348160042521/scratchpad/lists/php.php)
b=$(printf '%s\n' "$in" | node /tmp/claude-1000/s/348160042521/scratchpad/lists/js.js)
if [ "$a" == "$b" ]; then echo "SAME: $1"; else echo "DIFF: $1"; diff <(echo "$b") <(echo "$a") | head -30; fi
