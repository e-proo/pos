import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtempSync,writeFileSync,mkdirSync,rmSync} from 'node:fs';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import {execFileSync} from 'node:child_process';
import {selectReleaseRoute} from './pos-private-release-route.mjs';
const manifest='tools/acceptance/pos-release-candidate.json',hash='a'.repeat(64);
test('only exact marker push comparing whole reviewed baseline may select private scope',async()=>{
 const d=mkdtempSync(join(tmpdir(),'pos-private-route-'));
 try{
  const g=(...a)=>execFileSync('git',a,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  const commit=(m)=>{g('add','.');g('commit','-m',m);return g('rev-parse','HEAD')};
  g('init');g('config','user.name','Fixture');g('config','user.email','fixture@example.invalid');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});mkdirSync(join(d,'app/Views/items'),{recursive:true});
  const mark=(m)=>writeFileSync(join(d,manifest),JSON.stringify(m));
  mark({format:1,version:'1.0.0',nonce:'a'.repeat(32),sequence:1});
  writeFileSync(join(d,'app/Views/items/form.php'),'one');const base=commit('base');
  writeFileSync(join(d,'app/Views/items/form.php'),'two');const before=commit('view only');
  const m={format:2,base_commit:base,base_artifact_sha256:hash,version:'1.0.1',nonce:'b'.repeat(32),sequence:2};
  mark(m);const head=commit('exact private marker');
  const run={path:'.github/workflows/build-release.yml',head_sha:base,head_branch:'pos/development',head_repository:{full_name:'e-proo/pos'},event:'push',id:7,run_attempt:1,status:'completed',conclusion:'success'};
  const jobs=[{name:'Build',status:'completed',conclusion:'success'},...['Prepare Legacy Preview Draft','Create Official Release (Draft)'].map(name=>({name,status:'completed',conclusion:'skipped'}))];
  const art={name:'pos-unsigned-candidate-'+base,id:11,size_in_bytes:100,digest:'sha256:'+hash,expired:false,expires_at:'2099-01-01T00:00:00Z',workflow_run:{id:7,head_sha:base}};
  const p=(a=art)=>({runs:async()=>[run],jobs:async()=>jobs,artifacts:async()=>[a]});
  const request={cwd:d,repository:'e-proo/pos',ref:'refs/heads/pos/development',event:'push',before,head,provider:p()};
  assert.equal((await selectReleaseRoute(request)).profile,'private-app-presentation');
  for(const opts of [{event:'pull_request'},{ref:'refs/tags/1.0.1'},{before:base},{provider:p({...art,expired:true})},{provider:p({...art,digest:'sha256:'+'b'.repeat(64)})}])assert.equal((await selectReleaseRoute({...request,...opts})).profile,'full');
  g('reset','--hard',before);
  mark({...m,format:1});const extra=commit('malformed format');
  assert.equal((await selectReleaseRoute({...request,head:extra})).profile,'full');
  g('reset','--hard',before);
  mkdirSync(join(d,'app/Config'),{recursive:true});writeFileSync(join(d,'app/Config/Routes.php'),'protected');
  const changed=commit('protected config');mark(m);const protectedHead=commit('marker');
  assert.equal((await selectReleaseRoute({...request,before:changed,head:protectedHead})).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true})}
});
