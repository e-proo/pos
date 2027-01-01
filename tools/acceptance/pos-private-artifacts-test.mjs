import test from 'node:test';
import assert from 'node:assert/strict';
import {selectExactArtifact,downloadExactArtifact} from './pos-private-artifacts.mjs';
import {createHash} from 'node:crypto';
import {mkdtemp,readFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
const sha='a'.repeat(40);
const run={path:'.github/workflows/build-release.yml',head_sha:sha,head_branch:'pos/development',head_repository:{full_name:'e-proo/pos'},event:'push',id:7,run_attempt:1,status:'completed',conclusion:'success'};
const jobs=[{name:'Build',status:'completed',conclusion:'success'},...['Prepare Legacy Preview Draft','Create Official Release (Draft)'].map(name=>({name,status:'completed',conclusion:'skipped'}))];
const bytes=Buffer.from('fixture archive'),digest=createHash('sha256').update(bytes).digest('hex');
const art={name:'pos-unsigned-candidate-'+sha,id:11,size_in_bytes:bytes.length,digest:'sha256:'+digest,expired:false,expires_at:'2099-01-01T00:00:00Z',workflow_run:{id:7,head_sha:sha}};
const p=(runs=[run],j=jobs,a=[art])=>({runs:async()=>runs,jobs:async()=>j,artifacts:async()=>a});
test('read only latest exact build artifact, no publication or mismatched source',async()=>{
 assert.equal((await selectExactArtifact(p(),sha)).sha256,digest);
 await assert.rejects(selectExactArtifact(p([run,{...run,id:8,status:'completed',conclusion:'failure'}]),sha));
 await assert.rejects(selectExactArtifact(p([run],jobs,[{...art,expired:true}]),sha));
 await assert.rejects(selectExactArtifact(p([run],jobs,[{...art,workflow_run:{id:7,head_sha:'c'.repeat(40)}}]),sha));
 await assert.rejects(selectExactArtifact(p([run],jobs.map(x=>x.name==='Create Official Release (Draft)'?{...x,conclusion:'success'}:x)),sha));
});
test('artifact download refuses wrong digest and does not forward token to storage',async()=>{
 const d=await mkdtemp(join(tmpdir(),'pos-private-download-'));
 try{
  const a=await selectExactArtifact(p(),sha);
  const fetcher=async(url,options)=>{
   if(String(url).includes('api.github.com')){assert.ok(options.headers.Authorization);return new Response(null,{status:302,headers:{location:'https://fixture.blob.core.windows.net/exact.zip'}})}
   assert.equal(options.headers,undefined);return new Response(bytes);
  };
  await downloadExactArtifact(a,join(d,'ok.zip'),'fixture-token',fetcher);
  assert.deepEqual(await readFile(join(d,'ok.zip')),bytes);
  await assert.rejects(downloadExactArtifact({...a,sha256:'0'.repeat(64)},join(d,'wrong.zip'),'fixture-token',fetcher));
  await assert.rejects(downloadExactArtifact(a,join(d,'wrong-origin.zip'),'fixture-token',async()=>new Response(null,{status:302,headers:{location:'https://evil.example/file'}})));
 }finally{await rm(d,{recursive:true,force:true})}
});
