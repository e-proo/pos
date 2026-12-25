// Disposable GitHub Windows native acceptance fixture only. No remote resources.
import https from 'node:https';
import {readFileSync,writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {Readable} from 'node:stream';
import {verify} from 'node:crypto';
import {LocalD1,LocalR2} from './local-adapter.mjs';
import {TestPublisher} from '../test-publisher.mjs';
import {SqlStore,R2Objects,createGateway,sha256,random} from '../core.mjs';
if(process.env.GITHUB_ACTIONS!=='true'||process.platform!=='win32'||![4,5].includes(process.argv.length))throw Error('Disposable hosted Windows fixture only');
const [, ,fixture,work,mode]=process.argv;
if(mode&&!['manager','schema'].includes(mode))throw Error('Invalid lab mode');
const managerMode=mode==='manager',schemaMode=mode==='schema';
const unpack=b=>{const e=JSON.parse(b);return {e,b:Buffer.from(e.payload,'base64'),m:JSON.parse(Buffer.from(e.payload,'base64'))};};
const rawRoot=readFileSync(join(fixture,'root.json'));
if(await sha256(rawRoot)!==readFileSync(join(fixture,'root-sha.txt'),'utf8').trim())throw Error('Root fixture changed');
const root=unpack(rawRoot).m;
const verifier=async(bytes,role,channel,now)=>{
  const {e,b,m}=unpack(bytes),rule=root.roles[role],valid=new Set();
  for(const sig of e.signatures){const k=root.keys.find(v=>v.id===sig.key_id);
    if(k&&rule.keyids.includes(sig.key_id)&&sig.alg==='rsa-pkcs1-sha256'&&verify('sha256',Buffer.concat([Buffer.from('POS-UPDATE-METADATA-v1\n'),b]),k.pem,Buffer.from(sig.sig,'base64')))valid.add(k.id);}
  if(valid.size<rule.threshold||m.kind!==role||m.domain!==channel||m.expires_at<=now)throw Error('Invalid signed fixture');return m;
};
const db=new LocalD1(),bucket=new LocalR2(),store=new SqlStore(db),publisher=new TestPublisher(store,bucket,verifier,'isolated-test');
const now=Math.floor(Date.now()/1000);
const app=join(fixture,schemaMode?'app-schema-3':'app-2');
const runtime=join(fixture,managerMode||schemaMode?'manager-2':'php-runtime-2');
const catalog=readFileSync(join(fixture,schemaMode?'aggregate-app-schema.json':managerMode?'aggregate-app-manager.json':'aggregate-app-php.json')),archive=readFileSync(join(app,'release.zip'));
const contents=d=>({envelope:readFileSync(join(d,'package.json')),manifest:readFileSync(join(d,'manifest.json')),archive:readFileSync(join(d,'release.zip'))});
const packages=[contents(app),contents(runtime),...(schemaMode?[contents(join(fixture,'vc-runtime-5'))]:[])];
const draft=await publisher.draft({id:'native-app2',channel:'beta',visibility:'private',rollout:10000,catalog,packages,actor:{id:'builder',role:'builder'},now});
await publisher.approve('native-app2',draft,{id:'owner',role:'approver'},now);
await publisher.publish('native-app2',{id:'publisher',role:'publisher'},now);
const support=random();await store.run('INSERT INTO customers VALUES(?,?,?)','fixture-shop',1,'beta');
await store.run('INSERT INTO support_accounts VALUES(?,?,?,?,?)','fixture-support','fixture-shop',await sha256(support),1,now+3600);
const actor=await store.support(await sha256(support),now),activation=await store.issueActivation(actor,'fixture-shop',null,now);
let gateway,cut=false,ranges=0;
const tls={pfx:readFileSync(join(work,'cert.pfx')),passphrase:readFileSync(join(work,'pfx-pass.txt'),'utf8').replace(/^\uFEFF/,'').trim(),minVersion:'TLSv1.2'};
const server=https.createServer(tls,async(req,res)=>{
  try{
    const request=new Request(origin+req.url,{method:req.method,headers:req.headers,body:req.method==='POST'?Readable.toWeb(req):undefined,...(req.method==='POST'?{duplex:'half'}:{})});
    const r=await gateway(request);
    res.writeHead(r.status,Object.fromEntries(r.headers.entries()));
    if(r.status===206){ranges++;writeFileSync(join(work,'stats.json'),JSON.stringify({cut,ranges}));}
    if(!managerMode&&!schemaMode&&!cut&&r.status===200&&Number(r.headers.get('Content-Length'))>1000000&&req.url.startsWith('/v1/private/download/')){
      cut=true;writeFileSync(join(work,'stats.json'),JSON.stringify({cut,ranges}));
      const reader=r.body.getReader();let sent=0;
      try{while(sent<262144){const {done,value}=await reader.read();if(done)break;const chunk=value.subarray(0,Math.min(value.length,262144-sent));res.write(chunk);sent+=chunk.length;}
        res.flushHeaders();setTimeout(()=>res.destroy(),500);
      }finally{await reader.cancel();}
      return;
    }
    if(r.body)Readable.fromWeb(r.body).pipe(res);else res.end();
  }catch{res.destroy();}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='https://localhost:'+server.address().port;
gateway=createGateway({store,objects:new R2Objects(bucket),origin,remoteIdentity:()=> 'native-fixture'});
writeFileSync(join(work,'ready.json'),JSON.stringify({origin,activation:activation.code,device:activation.device,support,archive_sha256:await sha256(archive),archive_bytes:archive.length}));
