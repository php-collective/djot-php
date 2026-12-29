# parser2 lane handoff (djot-php)

Tools: cmp.php/cmp.js (repo vs djot.js on a JSON list of inputs); gen.py/php.php/js.js/cmp.py are the generated
dd attribute-line differential (python3 gen.py; node js.js cases.json > js.json; php php.php <repo> cases.json > out.json;
python3 cmp.py out.json [-v]). perf.php: wide table row timing (#403). mem.php: indented heading memory.

This branch (wip/parser2-dd-attribute-line, #383 #410 #411): 54 of 900 differential mismatches left (master 163).
Done: AttributeParser::isValid follows the djot.js scanner (rejects `title=%c%"100% done"`, accepts `#café`);
the dd last line must pass isSingleLineBlockAttribute (#383); endsInOpenBodyFence skips table and continuation
rows (#411) and multi-line attributes (#410); the dd lazy loop skips multi-line attribute lines (#410).
Open: list/quote paragraph then unindented fence then `{#d}` (scanner keeps canOpen false, djot.js opens the
fence); `{#d\n  x}` bare word is a boolean attribute (divergence), line dropped; a brace line after a
heading/list/quote is lazy text in djot-php but starts a paragraph in djot.js (general, top level too, unfiled).
No tests and no codex review yet.
