import json, re, sys
cases = json.load(open(sys.argv[1], encoding='utf-8'))
js = json.load(open(sys.argv[2], encoding='utf-8'))
ma = json.load(open(sys.argv[3], encoding='utf-8'))
br = json.load(open(sys.argv[4], encoding='utf-8'))
n = lambda h: re.sub(r'>\s+<', '><', h).strip()
mm = bm = reg = fix = 0
regs = []
for c, j, m, b in zip(cases, js, ma, br):
    mok = n(m) == n(j); bok = n(b) == n(j)
    mm += mok; bm += bok
    if mok and not bok: reg += 1; regs.append((c, j, b))
    if bok and not mok: fix += 1
print(f"cases={len(cases)} master_match={mm} branch_match={bm} fixed={fix} regressions={reg}")
for c, j, b in regs[:int(sys.argv[5]) if len(sys.argv) > 5 else 15]:
    print(json.dumps(c, ensure_ascii=False)); print('  js:', n(j)); print('  br:', n(b))
