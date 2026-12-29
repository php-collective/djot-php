import random, json, sys
random.seed(int(sys.argv[1]))
n=int(sys.argv[2])
ind=['', ' ', '  ', '   ', '    ', '\t', ' \t', '\t ']
blocks=['- a','- b','* c','1. d','---','-*-','* * *','~~~','~~~ json','```','{"a":1}','lazy','text','outside','> q','> - q','>','::: d',':::','# h','| x |','[r]: /u','{#i}','- ~~~','  ','','- - x',': t','text more','%%%','body']
cases=set()
while len(cases)<n:
    k=random.randint(2,7)
    lines=[]
    head=random.choice(['- x\n','- x\n\n',': t\n\n','> - x\n\n',' - x\n','','1. x\n\n',': t\n'])
    for _ in range(k):
        lines.append(random.choice(ind)+random.choice(blocks))
    s=head+'\n'.join(lines)+'\n'
    cases.add(s)
json.dump(sorted(cases),open(sys.argv[3],'w'))
