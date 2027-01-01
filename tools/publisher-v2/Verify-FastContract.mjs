import {loadPlan} from './ReleasePlan.mjs';
import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
const hash=b=>createHash('sha256').update(b).digest('hex');
const fixed=['.env.example','composer.lock','spark','public/.htaccess'];
const isContract=k=>fixed.includes(k)||k.startsWith('app/Config/')||k.startsWith('app/Database/Migrations/');
export function contractDifferences(oldManifest,newManifest){
 const a=oldManifest.files,b=newManifest.files;
 if(!a||!b||Array.isArray(a)||Array.isArray(b))throw Error('Invalid file inventory');
 for(const key of fixed)if(!a[key]||!b[key])throw Error('Protected update contract missing');
 const keys=[...new Set([...Object.keys(a),...Object.keys(b)])].filter(isContract).sort();
 return keys.filter(k=>JSON.stringify(a[k])!==JSON.stringify(b[k]));
}
if(process.argv.length===5){
 try{
  const p=await loadPlan(process.argv[2]),old=await readFile(process.argv[3]),candidate=await readFile(process.argv[4]);
  if(hash(old)!==p.beta_prior.manifest)throw Error('Installed prior manifest differs');
  const changes=contractDifferences(JSON.parse(old),JSON.parse(candidate));
  if(p.migration==='none'&&changes.length)throw Error('Fast update not safe; protected contract changed: '+changes.slice(0,12).join(', '));
  console.log(JSON.stringify({state:'release_contract_verified',migration:p.migration,protected_contract_changes:changes.length}));
 }catch(e){console.error(e.message);process.exitCode=1;}
}
