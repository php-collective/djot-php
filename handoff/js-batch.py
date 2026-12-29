import json, subprocess, sys, concurrent.futures as cf
inp, out = sys.argv[1], sys.argv[2]
cases = json.load(open(inp, encoding='utf-8'))
def run(s):
    r = subprocess.run(['node', '/tmp/claude-1000/s/348160042521/scratchpad/c380.mjs', json.dumps(s)], capture_output=True, text=True, encoding='utf-8')
    return r.stdout if r.returncode == 0 else 'ERR: ' + r.stderr[-200:]
with cf.ThreadPoolExecutor(16) as ex:
    res = list(ex.map(run, cases))
json.dump(res, open(out, 'w', encoding='utf-8'), ensure_ascii=False)
