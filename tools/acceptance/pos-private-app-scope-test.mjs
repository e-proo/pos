import test from 'node:test';
import assert from 'node:assert/strict';
import {mkdtempSync,writeFileSync,mkdirSync,rmSync,readFileSync,existsSync,chmodSync} from 'node:fs';
import {join} from 'node:path';
import {tmpdir} from 'node:os';
import {execFileSync} from 'node:child_process';
import {classifyApplicationPaths as scope,exactReleaseScope,exactDevelopmentScope,exportPrivateScopeContract} from './pos-private-app-scope.mjs';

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

test('custom Excel feature selects only its real regression group',()=>{
  const s=scope(['app/Helpers/importfile_helper.php','app/Libraries/ItemImportProfile.php','public/js/pos-item-import.js','app/Language/ar-EG/ItemImport.php','app/Language/zh-Hant/ItemImport.php','app/Views/items/form_csv_import.php','tools/acceptance/pos-item-import-workbook.mjs','tools/acceptance/pos-item-import-custom-browser.py']);
  assert.equal(s.profile,'private-app-business');
  assert.deepEqual(s.groups,['item_import']);
  assert.ok(s.php_tests.includes('tests/Libraries/ItemImportProfileTest.php'));
  assert.ok(s.static_tests.includes('tools/acceptance/pos-item-import-workbook.mjs'));
  assert.ok(s.browser_tests.includes('tools/acceptance/pos-item-import-custom-browser.py'));
});

test('leaf changes select only affected features; shared business dependencies widen intentionally',()=>{
  const cases=[
    ['app/Views/sales/register.php',['register']],
    ['public/js/pos-item-import.js',['item_import']],
    ['app/Controllers/Fx_retail.php',['fx']],
    ['app/Controllers/Opening_balances.php',['customer_debts']],
    ['app/Controllers/Supplier_payables.php',['supplier_payables']],
    ['app/Models/Reports/Inventory_summary.php',['reporting']],
    ['public/js/pos-supplier-payment.js',['supplier_payables']],
    ['public/js/pos-reports-workspace.js',['reporting']],
    ['app/Views/partial/header.php',['shared_ui']],
    ['app/Models/ItemUnitProfile.php',['fx','inventory','item_import','register']],
    ['app/Models/CashDrawer.php',['customer_debts','register','supplier_payables']],
    ['app/Models/FxRetail.php',['fx','reporting']],
    ['app/Helpers/tabular_helper.php',['reporting','shared_ui']]
  ];
  for(const [path,wanted] of cases){
    const out=scope([path]);
    assert.deepEqual(out.groups,[...wanted].sort(),path);
    assert.equal(out.runtime.php,'8.4.29');
    assert.deepEqual(out.database_matrix,[{php:'8.4',database:'mariadb:11.8.9'}]);
    assert.equal(out.release_authorized,false);
  }
});
test('selected and changed test inventory is exact, canonical and executable',()=>{
  const contract=exportPrivateScopeContract();
  const changed=['tests/Models/Reports/Inventory_summaryTest.php','tools/acceptance/pos-inventory-currency-browser.py'];
  const out=scope(['app/Models/Reports/Inventory_summary.php',...changed]);
  assert.deepEqual(out.groups,['reporting']);
  assert.deepEqual(out.changed_tests,[...changed].sort());
  assert.ok(out.php_tests.includes(changed[0]));
  assert.ok(out.browser_tests.includes(changed[1]));
  const suites=new Set(Object.values(contract.groups).flatMap(g=>[...g.php,...g.browser]));
  for(const tests of Object.values(contract.group_static_tests))for(const path of tests)suites.add(path);
  for(const path of suites){
    assert.ok(existsSync(new URL('../../'+path,import.meta.url)),path);
    assert.ok(contract.static_tests[path]?.length,path);
  }
  // A shared regression is owned by a single canonical group, not every
  // feature that happens to reuse the same class.
  const shared=scope(['app/Views/reports/tabular.php','tests/Models/SaleTest.php']);
  assert.deepEqual(shared.groups,['register','reporting']);
  assert.equal(scope(['app/Views/reports/tabular.php','tests/UnknownTest.php']).profile,'full');
});
test('protected infrastructure and unknown migration changes require full policy',()=>{
  for(const path of ['composer.json','composer.lock','package.json','package-lock.json','app/Config/Database.php','app/Config/Security.php',
    'app/Database/Migrations/20281201000000_Unknown.php','app/Controllers/Login.php','app/Models/Employee.php',
    'app/Filters/Csrf.php','tools/deployment/windows/PosNative.psm1','tools/publisher-v2/Release-App.ps1','update-gateway/core.mjs',
    'public/index.php','public/.htaccess']){
    assert.equal(scope(['app/Views/items/form.php',path]).profile,'full',path);
  }
});
test('only exact reviewed newly added schema bytes can qualify; bare paths never can',()=>{
 const migrations=exportPrivateScopeContract().schema_migrations;
 const paths=Object.keys(migrations).sort();assert.equal(paths.length,2);
 const migration=paths[0];
 const bytes=readFileSync(new URL('../../'+migration,import.meta.url));
 assert.equal(scope([migration,'app/Views/items/form.php']).profile,'full');
 const d=mkdtempSync(join(tmpdir(),'pos-private-schema-'));
 try{
  const g=(...args)=>execFileSync('git',args,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  const commit=m=>{g('add','.');g('commit','-m',m);return g('rev-parse','HEAD')};
  g('init');g('config','user.email','test@example.invalid');g('config','user.name','Fixture');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});mkdirSync(join(d,'app/Database/Migrations'),{recursive:true});
  const marker=join(d,'tools/acceptance/pos-release-candidate.json');
  const old=join(d,'app/Database/Migrations/20260001000000_Old.php');
  writeFileSync(marker,JSON.stringify({format:1,version:'1.0.0',sequence:1,nonce:'a'.repeat(32)}));
  writeFileSync(old,'old unchanged');const base=commit('base');
  const changeMarker=()=>writeFileSync(marker,JSON.stringify({format:1,version:'1.0.1',sequence:2,nonce:'b'.repeat(32)}));
  const reviewed=join(d,migration);
  writeFileSync(reviewed,bytes);changeMarker();const incomplete=commit('incomplete reviewed pair');
  assert.equal(exactReleaseScope(d,base,incomplete).profile,'full');
  const second=paths[1];const secondPath=join(d,second);
  const secondBytes=readFileSync(new URL('../../'+second,import.meta.url));
  writeFileSync(secondPath,secondBytes);const valid=commit('reviewed complete pair');
  const result=exactReleaseScope(d,base,valid);
  assert.equal(result.profile,'private-app-schema',result.reason);
  assert.deepEqual(result.schema_migrations,paths.map(path=>({path,sha256:migrations[path].sha256})));
  assert.deepEqual(result.groups,[...migrations[migration].groups].sort());
  assert.equal(result.release_authorized,false);
  const mutations=[
    ()=>writeFileSync(reviewed,Buffer.concat([bytes,Buffer.from('\n// altered')])),
    ()=>writeFileSync(secondPath,Buffer.concat([secondBytes,Buffer.from('\n// altered')])),
    ()=>rmSync(secondPath),
    ()=>writeFileSync(old,'modified existing migration'),
    ()=>rmSync(old),
    ()=>writeFileSync(join(d,'app/Database/Migrations/20270101153001_Unknown.php'),'unknown schema'),
    ()=>{mkdirSync(join(d,'app/Config'),{recursive:true});writeFileSync(join(d,'app/Config/Database.php'),'unknown config')},
    ()=>{mkdirSync(join(d,'public'),{recursive:true});writeFileSync(join(d,'public/.htaccess'),'protected runtime')},
    ()=>writeFileSync(join(d,'composer.lock'),'new dependency'),
    ()=>{chmodSync(reviewed,0o755)}
  ];
  for(const mutate of mutations){g('reset','--hard',valid);mutate();const bad=commit('bad scope');assert.equal(exactReleaseScope(d,base,bad).profile,'full');}
  // Identical file present in prior commit cannot be treated as an addition.
  g('reset','--hard',valid);writeFileSync(marker,JSON.stringify({format:1,version:'1.0.2',sequence:3,nonce:'c'.repeat(32)}));
  writeFileSync(reviewed,Buffer.concat([bytes,Buffer.from('\n// existing modified')]));
  assert.equal(exactReleaseScope(d,valid,commit('existing schema change')).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true})}
});
test('checked-in independent interpreter contract matches source policy exactly',()=>{
 const checked=JSON.parse(readFileSync(new URL('../../tools/deployment/pos-private-app-scope-policy.json',import.meta.url),'utf8'));
 assert.deepEqual(checked,exportPrivateScopeContract());
});

test('mixed policy/app history is accepted only at an exact single parent with marker-only head',()=>{
 const d=mkdtempSync(join(tmpdir(),'pos-private-mixed-'));
 try{
  const g=(...args)=>execFileSync('git',args,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  const commit=m=>{g('add','.');g('commit','-m',m);return g('rev-parse','HEAD')};
  g('init');g('config','user.email','test@example.invalid');g('config','user.name','Fixture');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});mkdirSync(join(d,'app/Views/items'),{recursive:true});
  mkdirSync(join(d,'tools/deployment'),{recursive:true});mkdirSync(join(d,'.github/workflows'),{recursive:true});
  const marker=join(d,'tools/acceptance/pos-release-candidate.json');
  const view=join(d,'app/Views/items/form.php');const policyFile=join(d,'tools/deployment/PosPrivateAppReview.php');
  writeFileSync(marker,JSON.stringify({format:1,version:'1.0.0',sequence:1,nonce:'a'.repeat(32)}));writeFileSync(view,'before');const base=commit('base');
  writeFileSync(policyFile,'policy v1');const oldPolicy=commit('original reviewed policy');
  writeFileSync(view,'after');commit('application delta');
  writeFileSync(policyFile,'policy v2');writeFileSync(join(d,'.github/workflows/pos-development-focused.yml'),'reviewed focused workflow');const policy=commit('revised policy parent');
  const next={format:2,version:'1.0.1',sequence:2,nonce:'b'.repeat(32),base_commit:base,base_artifact_sha256:'e'.repeat(64),policy_commit:policy};
  writeFileSync(marker,JSON.stringify(next));const head=commit('marker only');
  const out=exactReleaseScope(d,base,head);
  assert.equal(out.profile,'private-app-presentation',out.reason);
  assert.deepEqual(out.paths,['app/Views/items/form.php','tools/acceptance/pos-release-candidate.json']);
  assert.deepEqual(out.policy_overlay.paths,['.github/workflows/pos-development-focused.yml','tools/deployment/PosPrivateAppReview.php']);
  assert.equal(out.policy_overlay.commit,policy);
  assert.equal(out.release_authorized,false);
  g('reset','--hard',policy);writeFileSync(view,'unreviewed further app change');writeFileSync(marker,JSON.stringify(next));
  assert.equal(exactReleaseScope(d,base,commit('not marker only')).profile,'full');
  g('reset','--hard',policy);writeFileSync(marker,JSON.stringify({...next,policy_commit:oldPolicy}));
  assert.equal(exactReleaseScope(d,base,commit('old policy pin')).profile,'full');
  g('reset','--hard',policy);mkdirSync(join(d,'app/Config'),{recursive:true});writeFileSync(join(d,'app/Config/Routes.php'),'protected app settings');const badPolicy=commit('mixed protected change');
  writeFileSync(marker,JSON.stringify({...next,policy_commit:badPolicy}));
  assert.equal(exactReleaseScope(d,base,commit('bad policy marker')).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true})}
});
test('development scope never authorizes release or ignores changed policy and schema',()=>{
 const d=mkdtempSync(join(tmpdir(),'pos-dev-scope-'));
 try{
  const g=(...args)=>execFileSync('git',args,{cwd:d,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  const commit=m=>{g('add','.');g('commit','-m',m);return g('rev-parse','HEAD')};
  g('init');g('config','user.email','test@example.invalid');g('config','user.name','Fixture');
  mkdirSync(join(d,'public/css'),{recursive:true});mkdirSync(join(d,'app/Controllers'),{recursive:true});
  const css=join(d,'public/css/pos-mobile-sales.css');writeFileSync(css,'old');const before=commit('base');
  writeFileSync(css,'new');const presentation=commit('css');
  const plan=exactDevelopmentScope(d,before,presentation);
  assert.equal(plan.profile,'private-dev-presentation');
  assert.deepEqual(plan.groups,['register']);assert.deepEqual(plan.php_tests,[]);
  assert.deepEqual(plan.required_jobs,[]);assert.equal(plan.release_authorized,false);
  writeFileSync(join(d,'app/Controllers/Opening_balances.php'),'code');const logic=commit('customer debt');
  assert.equal(exactDevelopmentScope(d,presentation,logic).profile,'private-dev-business');
  assert.equal(exactDevelopmentScope(d,logic,presentation).profile,'full');
  mkdirSync(join(d,'tools/acceptance'),{recursive:true});writeFileSync(join(d,'tools/acceptance/pos-release-candidate.json'),'{}');
  assert.equal(exactDevelopmentScope(d,logic,commit('release marker')).profile,'full');
  g('reset','--hard',logic);mkdirSync(join(d,'app/Database/Migrations'),{recursive:true});
  const migration=Object.keys(exportPrivateScopeContract().schema_migrations)[0];
  writeFileSync(join(d,migration),readFileSync(new URL('../../'+migration,import.meta.url)));
  assert.equal(exactDevelopmentScope(d,logic,commit('reviewed migration only')).profile,'full');
  g('reset','--hard',logic);mkdirSync(join(d,'tools/deployment'),{recursive:true});
  writeFileSync(join(d,'tools/deployment/PosPrivateAppReview.php'),'policy');
  assert.equal(exactDevelopmentScope(d,logic,commit('policy changes')).profile,'full');
  g('reset','--hard',logic);chmodSync(css,0o755);
  assert.equal(exactDevelopmentScope(d,logic,commit('mode changed')).profile,'full');
 }finally{rmSync(d,{recursive:true,force:true})}
});
