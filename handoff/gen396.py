import json, random, sys
rnd = random.Random(int(sys.argv[2]) if len(sys.argv) > 2 else 396)
N = int(sys.argv[1])
def item():
    b = rnd.choice('-*+')
    sp = rnd.choice([' ', ' ', '  ', '   ', '    ', '\t', ' \t', '     '])
    box = rnd.choice(['[x]', '[X]', '[ ]', '[-]', '[/]', '[>]', '[]', '[xx]', '[x', '[ ]{.a}', '[link](u)', '[^1]', 'text', '[x]'])
    after = rnd.choice([' y', ' y', '\ty', '', '  y', 'y', ' [x] z', ' `c`'])
    return b + sp + box + after
def block():
    k = rnd.randint(1, 3)
    lines = []
    for _ in range(k):
        it = item()
        r = rnd.random()
        if r < 0.15: it = rnd.choice(['  ', '   ', '    ']) + it
        elif r < 0.25: it += '\n  ' + rnd.choice(['cont', '[x] cont', '-  [x] n', '- [x] n'])
        elif r < 0.32: it += '\n\n  ' + rnd.choice(['para', '-  [ ] n', '- [ ] n'])
        lines.append(it)
    s = rnd.choice(['\n', '\n\n']).join(lines)
    r = rnd.random()
    if r < 0.15: s = '\n'.join('> ' + l if l else '>' for l in s.split('\n'))
    elif r < 0.22: s = 'para\n' + s
    elif r < 0.27: s = '1. a\n\n   ' + s.replace('\n', '\n   ')
    elif r < 0.31: s = ': term\n\n  ' + s.replace('\n', '\n  ')
    elif r < 0.35: s = '```\n' + s + '\n```'
    elif r < 0.38: s = '[^1]\n\n[^1]: ' + s.replace('\n', '\n  ')
    return s
cases, seen = [], set()
for s in ['-  [x] y', '- [x] y', '*   [ ] Open', '-\t[x] y', '> -  [x] y', '-  [link](u)']:
    seen.add(s); cases.append(s)
while len(cases) < N:
    s = block()
    if s in seen: continue
    seen.add(s); cases.append(s)
json.dump(cases, sys.stdout, ensure_ascii=False)
