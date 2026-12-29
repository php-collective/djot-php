import random, json, sys
random.seed(int(sys.argv[1])); n=int(sys.argv[2])
ind=['','',' ','  ','  ','   ','    ','\t',' \t']
blocks=['- a','- b','+ c','1. d','2. e','---','-*-','***','~~~','~~~ json','```','```=html','x','lazy','outside','> q','> - q','::: d',':::','# h','{#i}','- ~~~','- - x','text','^ cap','[^n]: note','| a | b |','%%%']
heads=['- x\n\n',': t\n\n',' - x\n- y\n',': t\n\n  - a\n - b\n','> - x\n\n','1. x\n\n',': t\n\n  - a\n','- x\n\n  - a\n','[^n]: x\n\n','::: d\n- x\n\n','  - x\n- y\n\n']
cases=set()
while len(cases)<n:
    lines=[random.choice(ind)+random.choice(blocks) for _ in range(random.randint(1,5))]
    # sprinkle blanks
    if random.random()<0.3: lines.insert(random.randint(0,len(lines)),'')
    cases.add(random.choice(heads)+'\n'.join(lines)+'\n')
json.dump(sorted(cases),open(sys.argv[3],'w'))
