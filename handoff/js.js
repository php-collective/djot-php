const d = require('/media/mark/data/work/git/djot.js/lib/index.js');
const cases = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8'));
console.log(JSON.stringify(cases.map(c => d.renderHTML(d.parse(c, {warn: () => {}})))));
