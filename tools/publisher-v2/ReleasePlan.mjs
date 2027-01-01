import {readFile,lstat} from 'node:fs/promises';
import {dirname,join,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const hex=/^[a-f0-9]{64}$/,sha=/^[a-f0-9]{40}$/,ver=/^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$/;
const int=(v,min,max=2147483647)=>Number.isSafeInteger(v)&&v>=min&&v<=max;
const schema=v=>Number.isSafeInteger(v)&&v>=20261224030000&&v<=99999999999999;
const check=(x,m)=>{if(!x)throw Error('Release plan: '+m)};
const fields=(o,k)=>o&&typeof o==='object'&&!Array.isArray(o)&&Object.keys(o).sort().join(',')===k.split(',').sort().join(',');
export function validatePlan(p){
 check(fields(p,'format,source,version,sequence,catalog,schema_from_min,schema_from_max,schema_to,migration,from_sequence_min,from_sequence_max,beta_prior,stable_prior,catalog_prior')&&p.format===1,'invalid fields');
 check(sha.test(p.source)&&ver.test(p.version)&&int(p.sequence,2)&&int(p.catalog,2)&&p.catalog===p.catalog_prior+1,'invalid candidate identity');
 check(schema(p.schema_from_min)&&schema(p.schema_from_max)&&schema(p.schema_to)&&p.schema_from_min<=p.schema_from_max&&p.schema_from_max<=p.schema_to&&['none','schema'].includes(p.migration),'invalid schema range');
 check(p.migration!=='none'||p.schema_to===p.schema_from_min&&p.schema_to===p.schema_from_max&&p.from_sequence_min===p.from_sequence_max,'data migration cannot use fast path');
 check(int(p.from_sequence_min,1)&&int(p.from_sequence_max,p.from_sequence_min,p.sequence-1)&&p.from_sequence_max===p.sequence-1&&p.from_sequence_max-p.from_sequence_min<=1,'only previous one/two sequences may be targeted');
 check(fields(p.beta_prior,'release,catalog,application,sequence,schema,manifest,envelope')&&fields(p.stable_prior,'release,catalog,application,sequence'),'prior release identities required');
 for(const prior of [p.beta_prior,p.stable_prior])check(hex.test(prior.release)&&hex.test(prior.catalog)&&prior.application.match(/^\d{1,4}\.\d{1,4}\.\d{1,4}-[a-f0-9]{40}$/)&&prior.sequence===p.sequence-1,'prior channel package differs');
 check(hex.test(p.beta_prior.manifest)&&hex.test(p.beta_prior.envelope)&&schema(p.beta_prior.schema)&&p.beta_prior.schema>=p.schema_from_min&&p.beta_prior.schema<=p.schema_from_max,'prior Beta not compatible');
 return Object.freeze(p);
}
export async function loadPlan(path=join(dirname(fileURLToPath(import.meta.url)),'PLAN.json')){
 const st=await lstat(path);check(st.isFile()&&!st.isSymbolicLink()&&st.size>0&&st.size<16384,'invalid plan file');
 return validatePlan(JSON.parse(await readFile(path,'utf8')));
}
if(process.argv[1]&&fileURLToPath(import.meta.url)===resolve(process.argv[1])){
 try { const p=await loadPlan(process.argv[2]);console.log(JSON.stringify(p)); }catch(e){console.error(e.message);process.exitCode=1}
}
