import test from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtempSync,mkdirSync,writeFileSync,rmSync,symlinkSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {workingPaths,plan} from './pos-ci-dev-check.mjs';
test('local plan recognizes only known scoped smoke commands and never grants release or reuse',()=>{
 const style=plan(['public/css/pos-receipt-print.css']);
 assert.deepEqual(style.profiles,['style-build','styles']);
 assert.equal(style.local_checks.length,2);assert.ok(style.required_ci.some(x=>x.path.endsWith('build-release.yml')));
 assert.equal(style.release_authorized,false);assert.equal(style.reuse_authorized,false);
 const print=plan(['tools/acceptance/pos-print-core-render.py']);assert.deepEqual(print.profiles,['print']);assert.equal(print.local_checks.length,3);
 assert.equal(plan(['tools/acceptance/pos-native-schema-console-test.py']).local_checks.length,0);
 for(const paths of [null,['public/css/pos-receipt-print.css','app/Controllers/Sales.php'],['tools/acceptance/pos-release-candidate.json'],['package-lock.json']]){
  assert.equal(plan(paths).full_required,true);assert.equal(plan(paths).local_checks.length,0);
 }
 assert.equal(plan([]).state,'no_new_focused_check');
});
test('actual working-tree Git diff includes staged, unstaged and untracked paths; fails nonordinary/type change',()=>{
 const dir=mkdtempSync(join(tmpdir(),'pos-dev-plan-')),g=(...args)=>execFileSync('git',args,{cwd:dir,stdio:'ignore'});
 try{
  g('init','-q');g('config','user.name','Fixture');g('config','user.email','fixture@invalid.example');
  mkdirSync(join(dir,'public/css'),{recursive:true});mkdirSync(join(dir,'tools/acceptance'),{recursive:true});
  const css='public/css/pos-example.css',testFile='tools/acceptance/pos-ci-style-assets-test.mjs';
  writeFileSync(join(dir,css),'a{}');g('add',css);g('commit','-qm','base');
  assert.deepEqual(workingPaths(dir),[]);
  writeFileSync(join(dir,css),'a{color:red}');g('add',css);
  writeFileSync(join(dir,css),'a{color:blue}');writeFileSync(join(dir,testFile),'// fixture');
  assert.deepEqual(workingPaths(dir),[css,testFile]);assert.equal(plan(workingPaths(dir)).full_required,false);
  writeFileSync(join(dir,'package-lock.json'),'{}');assert.equal(plan(workingPaths(dir)).full_required,true);
  rmSync(join(dir,'package-lock.json'));rmSync(join(dir,css));
  if(process.platform!=='win32'){symlinkSync(testFile,join(dir,css));assert.throws(()=>workingPaths(dir));}
 }finally{rmSync(dir,{recursive:true,force:true});}
});
