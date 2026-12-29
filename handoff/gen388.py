import json, random, sys
rnd = random.Random(int(sys.argv[2]) if len(sys.argv) > 2 else 388)
N = int(sys.argv[1])
words = ['a', 'Note', 'size', 'it', 'b', 'x7', '6', 'model', 'key', 'Tip', 'em', "don", 'large', 'c']
toks = (['"'] * 8 + ["'"] * 8 + [':'] * 6 + [' '] * 8 + ['('] * 2 + [')'] * 2 + ['['] * 2 + [']'] * 2
        + ['-', '--', '_', '_', '*', '{', '}', '\n', ',', '.', '5', '`x`', '=', '/', '{"', '"}', "{'", "'}", '\\"',
   '](u)', '[', '{.c}', '^', '~', '{=', '=}', '{-', '-}', '`', '$`m`', '\\:', '\t', ' \n', '!', '?', ';', '<', 'http://x.y/a:b', '...'])
seeds = [
    '"Note:"', '("Tip:")', "Write \"Note:\" before it, or 'Tip:' instead.", "The 'size \"small' model:\"large\"",
    "key:''value'", "field:'Note:'", 'key:"value"', 'a="b" c', "The 6\" model:\"large\" a \" b:\" c",
    "\"a:\"b 'c:'d", "key:' and 'Tip:' x", "_\"a:_\"", "[\"a:]\"", "'it's: a'", "\"'a:' b:\"",
]
cases = list(seeds)
seen = set(cases)
while len(cases) < N:
    r = rnd.random()
    if r < 0.6:
        k = rnd.randint(3, 14)
        s = ''.join(rnd.choice(words) if rnd.random() < 0.35 else rnd.choice(toks) for _ in range(k))
    elif r < 0.85:
        # template: opener ... colon closer, with nesting and stale openers
        q1, q2 = rnd.choice(['"', "'"]), rnd.choice(['"', "'"])
        pre = rnd.choice(['', 'x ', '(', '[', 'The ', "it's ", '6" ', "'size ", '"size ', '_', '*', 'a - ', 'b:'])
        mid = rnd.choice(['Note:', 'a ' + q2 + 'b:' + q2 + ' c:', 'x:' + q2 + 'y', 'a' + q2 + ' b:', q2 + 'Tip:' + q2 + ' :', 'v:'])
        post = rnd.choice(['', ' x', ')', ']', ' and ' + q2 + 'c:' + q2, '\n' + q1 + 'd:' + q1, '_', '*', '.', ':' + q1 + 'z' + q1, 'b'])
        s = pre + q1 + mid + q1 + post
    else:
        parts = [rnd.choice(words) + ':' + rnd.choice(['"', "'", "''", '""']) + rnd.choice(words + ['', ' ']) + rnd.choice(['"', "'", '', ':"', ":'"]) for _ in range(rnd.randint(1, 3))]
        s = rnd.choice([' ', '\n', ' ' + rnd.choice(['"', "'"])]).join(parts)
    if rnd.random() < 0.15:
        s = rnd.choice(['> ', '- ', '# ', '1. ', '| ', '[^n]: ', '- [ ] ']) + s.replace('\n', ' ')
    if s.strip() == '' or s in seen:
        continue
    seen.add(s); cases.append(s)
json.dump(cases, sys.stdout, ensure_ascii=False)
