import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {LocalD1} from './local-adapter.mjs';
import {SqlStore} from '../core.mjs';
import {inspectOwnerAdminPlan,expectedOwnerSchema} from '../owner-admin-staging-plan.mjs';
const stage='a'.repeat(64),cfg={format:1,mode:'provider-staging',accountId:'b'.repeat(32),databaseId:'12345678-1234-1234-1234-123456789abc',bucketName:'pos-staging-admin-test',stageId:stage,origin:'https://pos-staging-'+stage.slice(0,16)+'.example.workers.dev',betaRootPin:'c'.repeat(64),routeMode:'workers-dev-staging',workersDevAccount:'example'};
const read=n=>readFileSync(new URL('../'+n,import.meta.url),'utf8');
function fixture(){
 const db=new LocalD1();db.db.exec(read('provider-staging-schema.sql'));
 db.db.prepare('INSERT INTO publisher_policy VALUES(1,?,?,?,?)').run('1'.repeat(64),'2'.repeat(64),cfg.betaRootPin,'4'.repeat(64));
 db.db.prepare('INSERT INTO provider_staging_identity VALUES(1,?,?,?,?)').run(stage,cfg.origin,'5'.repeat(64),cfg.betaRootPin);
 db.db.exec("INSERT INTO customers VALUES('stg-customer-fixture',1,'beta')");
 return {db,store:new SqlStore(db)};
}
test('read-only plan refuses to expose owner UI before schema is present',async()=>{
 const {db,store}=fixture();
 const a=await inspectOwnerAdminPlan(store,cfg);assert.equal(a.schema.state,'absent');assert.equal(a.proposed_worker_config,null);assert.equal(a.transport_snapshot.customers,1);assert.equal(a.remote_mutation,false);
 assert.equal(db.db.prepare("SELECT count(*) AS n FROM sqlite_master WHERE name LIKE 'owner_%'").get().n,0);
 assert.deepEqual(await inspectOwnerAdminPlan(store,cfg),a);
});
test('exact schema proposes existing isolated worker flags without mutation',async()=>{
 const {db,store}=fixture();db.db.exec(read('owner-admin-schema.sql'));const a=await inspectOwnerAdminPlan(store,cfg);
 assert.equal(a.schema.state,'exact');assert.equal(a.schema.observed_objects,(await expectedOwnerSchema()).length);assert.equal(a.schema.expected_sha256,a.schema.observed_sha256);
 assert.equal(a.proposed_worker_config.name,'pos-staging-'+stage.slice(0,16));assert.equal(a.proposed_worker_config.vars.POS_STAGING_ADMIN_UI,'enabled');assert.equal(a.proposed_worker_config.vars.POS_STAGING_OWNER_UI,'enabled');assert.equal(a.proposed_worker_config.preview_urls,false);assert.equal(a.requires_owner_deployment_approval,true);
 assert.equal(db.db.prepare('SELECT count(*) AS n FROM owner_admin_accounts').get().n,0);assert.equal(db.db.prepare('SELECT count(*) AS n FROM customers').get().n,1);
});
test('partial or altered schema refuses rollout and does not repair remotely',async()=>{
 const {db,store}=fixture();db.db.exec('CREATE TABLE owner_admin_accounts (id TEXT PRIMARY KEY)');const a=await inspectOwnerAdminPlan(store,cfg);
 assert.equal(a.schema.state,'partial_or_drifted');assert.equal(a.proposed_worker_config,null);assert.equal(a.next_action,'stop_reconcile_schema_no_retry');
 assert.equal(db.db.prepare("SELECT count(*) AS n FROM sqlite_master WHERE name LIKE 'owner_%'").get().n,1);
});
test('wrong origin or non-dedicated config is rejected',async()=>{
 const {store}=fixture();await assert.rejects(inspectOwnerAdminPlan(store,{...cfg,origin:'https://production.example.com'}));await assert.rejects(inspectOwnerAdminPlan(store,{...cfg,bucketName:'production-bucket'}));await assert.rejects(inspectOwnerAdminPlan(store,{...cfg,betaRootPin:'d'.repeat(64)}));
});
