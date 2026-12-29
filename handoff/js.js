const d=require('/media/mark/data/work/git/djot.js/lib/index.js');
let s=require('fs').readFileSync(0,'utf8');process.stdout.write(d.renderHTML(d.parse(s)));
