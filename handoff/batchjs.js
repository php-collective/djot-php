// fresh node process per case, as required: spawn child per case
const {execFileSync}=require('child_process');
const fs=require('fs');
const cases=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
const out=cases.map(c=>{try{return execFileSync('node',[__dirname+'/js.js'],{input:c,encoding:'utf8'})}catch(e){return 'EXC '+e.message}});
fs.writeFileSync(process.argv[3],JSON.stringify(out));
