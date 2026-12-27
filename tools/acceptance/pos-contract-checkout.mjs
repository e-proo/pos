// Release admission: installer and update compiler must consume the exact same
// tracked application contract bytes, independent of core.autocrlf and OS.
import {createHash} from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {lstatSync,readFileSync,readdirSync} from 'node:fs';
import {resolve,join} from 'node:path';
const root=resolve(execFileSync('git',['rev-parse','--show-toplevel'],{encoding:'utf8'}).trim());
const fixed=['.env.example','composer.lock','spark','public/.htaccess'];
const dirs=['app/Config','app/Database/Migrations'];
const git=(args)=>execFileSync('git',args,{cwd:root,encoding:'utf8',maxBuffer:4*1024*1024});
const oidType=git(['rev-parse','--show-object-format']).trim();
if(!['sha1','sha256'].includes(oidType))throw Error('Unsupported Git object format.');
const tracked=new Map();
for(const item of git(['ls-tree','-r','-z','HEAD','--',...fixed,...dirs]).split('\0').filter(Boolean)){
 const m=/^(100644|100755) blob ([a-f0-9]+)\t([^\r\n]+)$/.exec(item);
 if(!m||tracked.has(m[3]))throw Error('Invalid tracked contract entry.');
 tracked.set(m[3],m[2]);
}
function regular(p){const s=lstatSync(join(root,p));if(!s.isFile()||s.isSymbolicLink())throw Error('Unsafe contract file: '+p);}
function walk(d){const s=lstatSync(join(root,d));if(!s.isDirectory()||s.isSymbolicLink())throw Error('Unsafe contract directory: '+d);return readdirSync(join(root,d),{withFileTypes:true}).flatMap(e=>{const p=d+'/'+e.name;if(e.isDirectory()&&!e.isSymbolicLink())return walk(p);regular(p);return [p];});}
const files=[...fixed,...dirs.flatMap(walk)].sort();
if(files.length!==tracked.size||files.some(f=>!tracked.has(f)))throw Error('Contract inventory differs from tracked source.');
const records=[];
for(const f of files){
 regular(f);const b=readFileSync(join(root,f));
 if(b.includes(Buffer.from('\r\n')))throw Error('Noncanonical CRLF in contract: '+f);
 const id=createHash(oidType).update(`blob ${b.length}\0`).update(b).digest('hex');
 if(id!==tracked.get(f))throw Error('Contract differs from reviewed Git object: '+f);
 records.push({path:f,sha256:createHash('sha256').update(b).digest('hex')});
}
console.log(JSON.stringify({state:'canonical_contract_checkout_verified',commit:git(['rev-parse','HEAD']).trim(),files:records.length,contract_sha256:createHash('sha256').update(JSON.stringify(records)).digest('hex')}));
