const d = require('/media/mark/data/work/git/djot.js/lib/index.js');
const cases = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8'));
for (const c of cases) { console.log(JSON.stringify(c)); process.stdout.write(d.renderHTML(d.parse(c, {warn: ()=>{}}))); console.log('----'); }
