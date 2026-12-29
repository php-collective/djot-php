const d=await import('/media/mark/data/work/git/djot.js/lib/index.js');
const s=JSON.parse(process.argv[2]); process.stdout.write(d.renderHTML(d.parse(s)));
