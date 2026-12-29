import json,sys
cases=json.load(open(sys.argv[1]));js=json.load(open(sys.argv[2]));m=json.load(open(sys.argv[3]));b=json.load(open(sys.argv[4]))
reg=[];fix=[];both=0;ok=0
for c,j,mm,bb in zip(cases,js,m,b):
    if bb==j: ok+=1
    if mm==j and bb!=j: reg.append(c)
    if mm!=j and bb==j: fix.append(c)
    if mm!=j and bb!=j: both+=1
print(f"cases={len(cases)} branch_match={ok} master_mismatch_total={sum(1 for x,y in zip(js,m) if x!=y)} branch_mismatch_total={len(cases)-ok} regressions={len(reg)} fixes={len(fix)}")
for r in reg[:int(sys.argv[5]) if len(sys.argv)>5 else 15]: print('REG', json.dumps(r))
