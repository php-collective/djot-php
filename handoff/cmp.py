import json, re, sys, collections
cases = json.load(open('cases.json', encoding='utf-8'))
php = json.load(open(sys.argv[1], encoding='utf-8'))
js = json.load(open('js.json', encoding='utf-8'))
def norm(h): return re.sub(r'<dd[^>]*>', '<dd>', h).replace('\n</p>', '</p>').replace('\n</h1>', '</h1>')
def skip(c):
    # A brace line that opens no valid attribute after a heading, list or quote: general lazy-line gap, not dd attributes.
    lines = c[6:].split('\n')
    return lines[0].strip()[:1] in ('#', '-', '>') and any(l.strip().startswith('{') and not l.strip().endswith('}') for l in lines)
bad = collections.Counter()
for c, p, j in zip(cases, php, js):
    if skip(c): continue
    if norm(p) != norm(j):
        bad[c.rstrip('\n').split('\n')[-1]] += 1
        if '-v' in sys.argv:
            print(json.dumps(c, ensure_ascii=False)); print(p); print(j); print('----')
print('mismatches', sum(bad.values()), bad.most_common())
