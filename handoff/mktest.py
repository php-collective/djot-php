import subprocess
D = '/tmp/claude-1000/s/348160042521/scratchpad/lists/'
cases = [
    ('thematic break ends a nested list item and its lazy line', '- x\n\n  - a\n  ---\noutside\n'),
    ('lazy line continues the nested item paragraph', '- x\n\n  - a\nlazy\n'),
    ('closed fence in an item leaves no lazy paragraph', '- x\n\n  ~~~\n  a\n  ~~~\noutside\n'),
    ('lazy line continues a quote in an item', '- x\n\n  > a\nlazy\n'),
    ('definition: thematic break after a nested list', ': t\n\n  - a\n  ---\noutside\n'),
    ('definition: star break after a nested list', ': t\n\n  - a\n  -*-\noutside\n'),
    ('definition: backtick fence after a nested list', ': t\n\n  - a\n  ```\n  x\noutside\n'),
    ('definition: tilde fence with info after a nested list', ': t\n\n  - a\n  ~~~ json\n  {"a":1}\noutside\n'),
    ('definition: lazy line continues a nested list item', ': t\n\n  - a\nlazy\n'),
    ('definition: lazy cut before a continuation description', ': t\n\n  - a\n  ---\noutside\n: +\n\n  x\n'),
    ('lazy line continues a heading in an item', '- x\n\n  # h\nlazy\n'),
    ('nested items end at the break their lazy line follows', '- x\n\n  - y\n\n    - a\n    ---\n  out\nafter\n'),
    ('definition: nested definition ends before an outer paragraph', ': t\n\n  : u\n\n    - a\n    ---\n  outside\nafter\n'),
    ('definition: fence in a closed list item leaves the next item open', ': t\n\n  - first\n\n    ~~~\n    body\n  - next\nlazy\n'),
    ('definition: fence after a heading in a closed list item', ': t\n\n  # h\n  - first\n\n    ~~~\n    body\n  - next\nlazy\n'),
    ('definition: fence line in a reference URL', ': t\n\n  [r]: url\n    ~~~\n  [r][]\nlazy\n'),
    ('item body before nested lines keeps its definition', '- : t\n\n    - a\n    ~~~\n  # h\nlazy\n'),
    ('item fence then sibling then lazy line', '- a\n  - ~~~\n    body\n  - b\nlazy\n'),
    ('quoted list item then a break then a lazy line', '  > - a\n\n     text\n  ---\nlazy\n'),
]


def php(repo, s):
    code = 'require "%s/vendor/autoload.php"; echo (new Djot\\DjotConverter())->convert(stream_get_contents(STDIN));' % repo
    return subprocess.run(['php', '-r', code], input=s, capture_output=True, text=True).stdout


def q(x):
    return '"' + x.replace('\\', '\\\\').replace('"', '\\"').replace('$', '\\$').replace('\n', '\\n') + '"'


out = []
for name, s in cases:
    js = subprocess.run(['node', D + 'js.js'], input=s, capture_output=True, text=True).stdout
    b = php('/tmp/djot-php-lists', s)
    m = php('/tmp/djot-php-lists-master', s)
    print(name, 'branch', 'OK' if b == js else 'DIFF', 'master', 'OK' if m == js else 'FAIL')
    out.append("            '%s' => [\n                %s,\n                %s,\n            ],\n" % (name, q(s), q(js)))
open(D + 'entries.txt', 'w', encoding='utf-8').write(''.join(out))
