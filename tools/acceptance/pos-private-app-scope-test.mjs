import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtempSync,writeFileSync,mkdirSync,rmSync} from 'node:fs';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import {execFileSync} from 'node:child_process';
import {classifyApplicationPaths as scope,exactReleaseScope} from './pos-private-app-scope.mjs';

test('exact application scope selects current private runtime and affected suites',()=>{
 const p=scope(['app/Controllers/Items.php','app/Models/ItemUnitProfile.php','app/Views/items/form.php','tests/Models/ItemUnitProfileTest.php','tools/acceptance/pos-item-units.py','tools/acceptance/pos-release-candidate.json']);
 assert.equal(p.profile,'private-app-business');
 assert.deepEqual(p.database_matrix,[{php:'8.4',database:'mariadb:11.8.9'}]);
 assert.equal(p.runtime.php,'8.4.29');
 assert.ok(p.php_tests.includes('tests/Controllers/ItemsControllerTest.php'));
 assert.ok(p.php_tests.includes('tests/Controllers/SalesControllerTest.php'));
 assert.ok(p.browser_tests.includes('tools/acceptance/pos-item-units.py'));
 assert.equal(p.release_authorized,false);
 const u=scope(['app/Views/items/form.php','tools/acceptance/pos-release-candidate.json']);
 assert.equal(u.profile,'private-app-presentation');
 assert.ok(u.browser_tests.includes('tools/acceptance/pos-item-units.py'));
 const css=scope(['public/css/pos-mobile-sales.css','tools/acceptance/pos-release-candidate.json']);
 assert.equal(css.profile,'private-app-presentation');assert.deepEqual(css.groups,['register']);assert.deepEqual(css.php_tests,[]);
 assert.equal(scope(['public/css/pos-unknown.css']).profile,'full');
});
test('protected or unknown files fail closed, including accidental marker-only plan',()=>{
 for(const p of ['composer.lock','package-lock.json','app/Config/Routes.php','app/Database/Migrations/new.php','app/Filters/Auth.php','.github/workflows/pos-private-application-release.yml','tools/deployment/PosPublisherReview.php','update-gateway/core.mjs','app/Models/Unknown.php','public/resources/js/built.js','../file.php','tools/acceptance/pos-release-candidate.json']){
  assert.equal(scope([p]).profile,'full',p);
 }
 assert.equal(scope(['app/Views/items/form.php','app/Database/Migrations/new.php']).profile,'full');
 assert.equal(scope(['tests/Controllers/ItemsControllerTest.php']).profile,'full');
 assert.equal(scope(['app/Views/items/form.php','app/Views/items/form.php']).profile,'full');
});
test('real git delta includes all changes since accepted base, not just marker commit',()=>{
 const d=mkdtempSync(join(tmpdir(),'pos-private-scope-'));
 try{
  const g=(...args)=>execFileSync('git',args,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  g('init');g('config','user.email','test@example.invalid');g('config','user.name','Fixture');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});mkdirSync(join(d,'app/Views/items'),{recursive:true});
  const marker=join(d,'tools/acceptance/pos-release-candidate.json');
  writeFileSync(marker,JSON.stringify({format:1,version:'1.0.0',sequence:1,nonce:'a'.repeat(32)}));
  writeFileSync(join(d,'app/Views/items/form.php'),'one');
  g('add','.');g('commit','-m','base');const base=g('rev-parse','HEAD');
  writeFileSync(join(d,'app/Views/items/form.php'),'two');
  g('add','.');g('commit','-m','view change');
  writeFileSync(marker,JSON.stringify({format:1,version:'1.0.1',sequence:2,nonce:'b'.repeat(32)}));g('add','.');g('commit','-m','marker');const head=g('rev-parse','HEAD');
  const p=exactReleaseScope(d,base,head);assert.equal(p.profile,'private-app-presentation');assert.ok(p.paths.includes('app/Views/items/form.php'));
  assert.equal(exactReleaseScope(d,head,base).profile,'full');
  mkdirSync(join(d,'app/Config'),{recursive:true});writeFileSync(join(d,'app/Config/Routes.php'),'protected');g('add','.');g('commit','-m','protected');
  assert.equal(exactReleaseScope(d,base,g('rev-parse','HEAD')).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true});}
});

test('separately reviewed policy-only overlay does not require unrelated application checks',()=>{
 const d=mkdtempSync(join(tmpdir(),'pos-private-overlay-'));
 try{
  const g=(...args)=>execFileSync('git',args,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  const commit=m=>{g('add','.');g('commit','-m',m);return g('rev-parse','HEAD')};
  g('init');g('config','user.email','test@example.invalid');g('config','user.name','Fixture');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});mkdirSync(join(d,'app/Views/items'),{recursive:true});
  const marker=join(d,'tools/acceptance/pos-release-candidate.json');
  writeFileSync(marker,JSON.stringify({format:1,version:'1.0.0',sequence:1,nonce:'a'.repeat(32)}));
  writeFileSync(join(d,'app/Views/items/form.php'),'one');const base=commit('base');
  mkdirSync(join(d,'tools/deployment'),{recursive:true});writeFileSync(join(d,'tools/deployment/PosPrivateAppReview.php'),'reviewed policy only');const policy=commit('policy');
  writeFileSync(join(d,'app/Views/items/form.php'),'two');commit('application only');
  const mark={format:2,version:'1.0.1',sequence:2,nonce:'b'.repeat(32),base_commit:base,base_artifact_sha256:'e'.repeat(64),policy_commit:policy};
  writeFileSync(marker,JSON.stringify(mark));const head=commit('candidate');
  const p=exactReleaseScope(d,base,head);assert.equal(p.profile,'private-app-presentation');
  assert.deepEqual(p.policy_overlay.paths,['tools/deployment/PosPrivateAppReview.php']);
  assert.equal(p.policy_overlay.commit,policy);
  assert.ok(p.paths.includes('app/Views/items/form.php'));
  writeFileSync(join(d,'tools/deployment/PosPrivateAppReview.php'),'modified after review');const bad=commit('unreviewed override');
  assert.equal(exactReleaseScope(d,base,bad).profile,'full');
  g('reset','--hard',policy);mkdirSync(join(d,'app/Config'),{recursive:true});
  writeFileSync(join(d,'app/Config/Routes.php'),'protected app configuration');const badPolicy=commit('protected overlay');
  writeFileSync(marker,JSON.stringify({...mark,policy_commit:badPolicy}));
  const badHead=commit('invalid candidate');
  assert.equal(exactReleaseScope(d,base,badHead).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true})}
});

test('custom Excel feature selects only its real regression group plus related sales and inventory',()=>{
  const s=scope(['app/Helpers/importfile_helper.php','app/Libraries/ItemImportProfile.php','public/js/pos-item-import.js','app/Language/ar-EG/ItemImport.php','app/Language/zh-Hant/ItemImport.php','app/Views/items/form_csv_import.php','tools/acceptance/pos-item-import-workbook.mjs','tools/acceptance/pos-item-import-custom-browser.py']);
  assert.equal(s.profile,'private-app-business');
  assert.ok(s.groups.includes('item_import'));
  assert.ok(s.php_tests.includes('tests/Libraries/ItemImportProfileTest.php'));
  assert.ok(s.static_tests.includes('tools/acceptance/pos-item-import-workbook.mjs'));
  assert.ok(s.browser_tests.includes('tools/acceptance/pos-item-import-custom-browser.py'));
});
