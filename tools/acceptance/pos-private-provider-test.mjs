// TEST only: actual isolated SQLite/R2 adapter and pinned PHP publication verifier.
// No provider credentials, network requests, or production resources.
import {mkdtemp,readFile,cp,mkdir,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,dirname} from 'node:path';
import {fileURLToPath,pathToFileURL} from 'node:url';
import assert from 'node:assert/strict';
import {LocalD1,LocalR2} from '../../update-gateway/test/local-adapter.mjs';
import {SqlStore,sha256,random} from '../../update-gateway/core.mjs';
const root=fileURLToPath(new URL('../../',import.meta.url));
const dir=process.env.POS85_SCOPED_FIXTURE;
if(!dir||!dir.startsWith('/tmp/pos85-review-fixture-'))throw Error('Explicit disposable public fixture required');
const read=n=>readFile(join(dir,n));const pins=JSON.parse(await read('pins.json')),now=()=>pins.now;
const temp=await mkdtemp(join(tmpdir(),'pos85-provider-test-'));
let db;
try{
 const source=join(root,'update-gateway'),gateway=join(temp,'update-gateway');
 await cp(source,gateway,{recursive:true,filter:p=>!p.includes('node_modules')&&!p.includes('/.git')});
 await mkdir(join(temp,'tools'),{recursive:true});await cp(join(root,'tools','deployment'),join(temp,'tools','deployment'),{recursive:true});
 await cp(join(dir,'pos-private-app-reviewed-context.json'),join(temp,'tools','deployment','pos-private-app-reviewed-context.json'));
 const {PublisherAuthority}=await import(pathToFileURL(join(gateway,'publisher-authority.mjs')).href);
 db=new LocalD1();const bucket=new LocalR2(),store=new SqlStore(db);
 await store.run('INSERT INTO publisher_policy VALUES(1,?,?,?,?)',pins.review_pin,pins.owner_pin,pins.beta_root_pin,pins.stable_root_pin);
 const cfg={store,bucket,php:process.env.POS_TEST_PHP??'php',reviewPem:await read('review.pem'),ownerPem:await read('owner.pem'),betaRoot:await read('beta-root.json'),stableRoot:await read('stable-root.json'),now,mode:'isolated-test'};
 const authority=new PublisherAuthority(cfg),tokens={builder:random(),approver:random(),publisher:random()};
 for(const [role,token] of Object.entries(tokens))await store.run('INSERT INTO publisher_accounts VALUES(?,?,?,1,?)',role,role,await sha256(token),now()+3000);
 for(const [id,channel] of [['stg-pilot-fbb0a9a3055a464a','beta'],['other-beta','beta'],['cashier-7050-01','stable'],['other-stable','stable']])await store.run('INSERT INTO customers VALUES(?,1,?)',id,channel);
 const bundle=async(channel)=>({ci:await read('ci.json'),decision:await read(channel+'-decision.json'),...(channel==='stable'?{beta:await read('beta-proof.json')}:{}),artifact:await read('artifact.zip'),catalog:await read(channel+'-catalog.json'),package:await read(channel+'-package.json'),archive:await read('release.zip'),manifest:await read('manifest.json'),buildEvidence:await read('build-evidence.json'),sbom:await read('sbom.cdx.json')});
 const beta=await bundle('beta'),stable=await bundle('stable');
 await assert.rejects(authority.draft(tokens.builder,'stable',stable),/Beta build/);
 await assert.rejects(authority.draft(tokens.publisher,'beta',beta));
 await assert.rejects(authority.draft(tokens.builder,'beta',{...beta,archive:Buffer.from('tampered')}));
 const d=await authority.draft(tokens.builder,'beta',beta);
 await assert.rejects(authority.publish(tokens.publisher,d.release));
 await authority.approve(tokens.approver,d.release,d.digest);await authority.publish(tokens.publisher,d.release);
 assert.equal((await store.current('beta','private',0,now(),'stg-pilot-fbb0a9a3055a464a')).id,d.release);
 assert.equal(await store.current('beta','private',0,now(),'other-beta'),null);
 const s=await authority.draft(tokens.builder,'stable',stable);
 await authority.approve(tokens.approver,s.release,s.digest);await authority.publish(tokens.publisher,s.release);
 assert.equal((await store.current('stable','private',0,now(),'cashier-7050-01')).id,s.release);
 assert.equal(await store.current('stable','private',0,now(),'other-stable'),null);
 console.log('PASS isolated signed scoped Beta -> Stable, seat restriction, wrong role, wrong bytes, pre-Beta rejection. No production publication.');
}finally{db?.db?.close();await rm(temp,{recursive:true,force:true})}
