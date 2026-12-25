// Explicit opt-in marker; output restricted to ASCII validated values.
import {readFileSync,lstatSync} from 'node:fs';
const p=process.argv[2];
if(process.argv.length!==3||!p||!lstatSync(p).isFile()||lstatSync(p).isSymbolicLink()||lstatSync(p).size>4096)throw Error('Invalid candidate request file');
const v=JSON.parse(readFileSync(p,'utf8'));
if(!v||Object.keys(v).sort().join(',')!=='format,nonce,sequence,version'||v.format!==1||typeof v.version!=='string'||v.version.length>50||!/^[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9]+(?:[.-][a-z0-9]+)*)?$/.test(v.version)||!Number.isSafeInteger(v.sequence)||v.sequence<1||v.sequence>2147483647||typeof v.nonce!=='string'||!/^[a-f0-9]{32}$/.test(v.nonce))throw Error('Invalid candidate request metadata');
process.stdout.write('requested=true\nversion='+v.version+'\nsequence='+v.sequence+'\n');
