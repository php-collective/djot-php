import json, itertools
prefixes = ["", "  intro\n", "  | a |\n", "  {.sample\n    .bar}\n", "  # h\n", "  ---\n", "  - item\n", "  > q\n", "  {.c}\n"]
middles = ["", "  ~~~\n", "  ~~~\n  code\n", "  ~~~\n  code\n  ~~~\n", "\n"]
lasts = ["{#d}", "{a + b}", "{.c %comment%}", "{title=%c%\"100% done\"}", "{#d .c key=\"v\"}", "{.c",
         "{#café .note}", "{=x=}", "{%c%}", "{ }", "{#d}x", "{.c} ", "{key=\"a}b\"}", "{#a #b}",
         "{key=v}", "{.c\n    #d}", "{#d\n  x}", "{-x-}", "{title=\"a %b% c\"}", "{.c .d}"]
cases = []
for p, m, l in itertools.product(prefixes, middles, lasts):
    cases.append(": t\n\n" + p + m + "  " + l + "\n")
json.dump(cases, open('cases.json', 'w', encoding='utf-8'), ensure_ascii=False)
print(len(cases))
