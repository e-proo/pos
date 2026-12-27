import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {mkdir} from 'node:fs/promises';
import {chromium} from 'playwright-core';
import {supportAdminAsset} from '../support-admin.mjs';

const out=process.env.POS_BROWSER_ARTIFACTS||'admin-browser-artifacts';
await mkdir(out,{recursive:true});
const server=createServer(async(req,res)=>{
 const asset=supportAdminAsset(new URL(req.url,'http://127.0.0.1').pathname,true);
 if(!asset){res.writeHead(404);res.end();return;}
 res.writeHead(asset.status,Object.fromEntries(asset.headers));res.end(await asset.text());
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port;
let browser;
try{
 browser=await chromium.launch({executablePath:process.env.POS_CHROME,headless:true});
 for(const [width,height] of [[1366,900],[390,844],[320,568]]){
  const context=await browser.newContext({viewport:{width,height},locale:'ar',permissions:['clipboard-read','clipboard-write']});
  const page=await context.newPage(),native=[],errors=[],external=[],writes=[],audit=[];
  let customer=null,active=true,revoked=false;
  const cid='stg-customer-modal-test',supportCustomer='fixture-customer',did='device-'+ 'long-identifier-'.repeat(5)+'123';
  page.on('dialog',async d=>{native.push(d.type());await d.dismiss();});
  page.on('pageerror',e=>errors.push(e.message));
  page.on('request',q=>{if(!q.url().startsWith(origin+'/'))external.push(q.url());});
  await page.route('**/v1/**',async route=>{
   const path=new URL(route.request().url()).pathname,body=route.request().postDataJSON(),owner=path.startsWith('/v1/owner/');
   const expected='Bearer '+(owner?'a':'b').repeat(64);
   if(route.request().headers().authorization!==expected){await route.fulfill({status:401,json:{}});return;}
   let response,status=200;
   if(path==='/v1/owner/overview')response={customers:{items:customer?[{id:customer,active:active?1:0,channel:'beta',device_count:0}]:[],next:null},recent_audit:audit};
   else if(path==='/v1/owner/customer-create'){writes.push({path,body});customer=body.customer;audit.unshift({customer_id:customer,action:'create',at:1800000000});response={state:'customer_created'};status=201;}
   else if(path==='/v1/owner/customer-status'){writes.push({path,body});active=body.active;audit.unshift({customer_id:customer,action:active?'enable':'suspend',at:1800000001});response={state:'customer_'+(active?'enabled':'suspended')};}
   else if(path==='/v1/support/overview')response={customers:{items:[{id:supportCustomer,active:1,channel:'beta',active_devices:revoked?0:1,device_count:1}],next:null},selected:body.customer?{id:supportCustomer,active:1,channel:'beta'}:null,devices:{items:body.customer?[{id:did,customer_id:supportCustomer,channel:'beta',active:revoked?0:1,created:1800000000,expires:Date.now()/1000+7200}]:[],next:null},releases:[]};
   else if(path==='/v1/support/activation'){writes.push({path,body});response={code:'c'.repeat(64),expires:1800007200};status=201;}
   else if(path==='/v1/support/revoke'){writes.push({path,body});revoked=true;response={state:'revoked'};}
   else {await route.fulfill({status:404,json:{}});return;}
   await route.fulfill({status,json:response});
  });
  const el=id=>page.locator('#'+id),modal=el('actionDialog'),entry=el('actionEntry'),confirm=el('actionConfirm');
  const show=async()=>{await modal.waitFor({state:'visible'});assert.equal(await modal.getAttribute('aria-labelledby'),'actionTitle');assert.equal(await modal.getAttribute('aria-describedby'),'actionDescription');const box=await modal.boundingBox();assert(box&&box.x>=-1&&box.y>=-1&&box.x+box.width<=width+1&&box.y+box.height<=height+1,'dialog must remain inside viewport');assert(await modal.evaluate(d=>d.scrollWidth<=d.clientWidth+1),'no horizontal overflow');};
  const close=async()=>{await modal.waitFor({state:'hidden'});await page.waitForFunction(()=>document.getElementById('actionEntry').value===''&&document.getElementById('actionExpected').value==='');assert.equal(await entry.inputValue(),'');assert.equal(await el('actionExpected').inputValue(),'');};
  const exact=async value=>{await entry.fill(value);assert.equal(await confirm.isEnabled(),true);};
  const login=async role=>{await el('role').selectOption(role);await el('token').fill((role==='owner'?'a':'b').repeat(64));await el('connect').click();await el(role==='owner'?'ownerWorkspace':'workspace').waitFor({state:'visible'});};
  await page.goto(origin+'/admin');await login('owner');await el('ownerCreateNav').click();await el('newCustomer').fill(cid);await el('createCustomer').click();await show();
  assert.equal(await confirm.isDisabled(),true);assert.equal(await el('actionExpected').inputValue(),'CREATE '+cid);
  await entry.fill('CREATE wrong');assert.equal(await confirm.isDisabled(),true);await entry.press('Enter');assert.equal(writes.length,0);
  await el('actionCopy').click();await page.waitForFunction(()=>document.getElementById('actionCopyNotice').textContent.includes('تم نسخ'));
  assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),'CREATE '+cid);
  await el('actionCancel').click();await close();assert.equal(writes.length,0);assert.equal(await page.evaluate(()=>document.activeElement.id),'createCustomer');
  await el('createCustomer').click();await show();assert.equal(await entry.inputValue(),'');
  await exact('CREATE '+cid);await page.screenshot({path:out+'/owner-create-'+width+'.png'});await confirm.click();await close();await el('ownerCustomers').getByText(cid,{exact:true}).waitFor();
  assert.deepEqual(writes[0],{path:'/v1/owner/customer-create',body:{customer:cid,confirm:'CREATE '+cid}});
  const suspend=()=>el('ownerCustomers').getByRole('button',{name:'إيقاف الوصول',exact:true}).click();
  await suspend();await show();assert.equal(await modal.getAttribute('data-risk'),'danger');await page.keyboard.press('Escape');await close();assert.equal(writes.length,1);
  await suspend();await show();await exact('SUSPEND '+cid);await page.screenshot({path:out+'/owner-suspend-'+width+'.png'});await confirm.click();await close();
  const enable=el('ownerCustomers').getByRole('button',{name:'تمكين الوصول',exact:true});await enable.waitFor();assert.deepEqual(writes[1],{path:'/v1/owner/customer-status',body:{customer:cid,active:false,expected_active:true,confirm:'SUSPEND '+cid}});
  await enable.click();await show();await exact('ENABLE '+cid);await confirm.click();await close();await el('ownerCustomers').getByRole('button',{name:'إيقاف الوصول',exact:true}).waitFor();assert.deepEqual(writes[2],{path:'/v1/owner/customer-status',body:{customer:cid,active:true,expected_active:false,confirm:'ENABLE '+cid}});
  await el('ownerAuditNav').click();assert.equal(await el('ownerAudit').locator('tr').count(),3);
  await el('ownerLogout').click();await login('support');await el('customers').getByRole('button',{name:'الأجهزة',exact:true}).click();await el('devicePanel').waitFor({state:'visible'});
  await el('activation').click();await show();assert.equal(await el('actionTyped').isHidden(),true);assert.equal(await confirm.isEnabled(),true);await el('actionClose').click();await close();assert.equal(writes.length,3);
  await el('activation').click();await show();await page.screenshot({path:out+'/support-activate-'+width+'.png'});await confirm.click();await close();await el('activationResult').waitFor({state:'visible'});assert.deepEqual(writes[3],{path:'/v1/support/activation',body:{customer:supportCustomer,replace:null}});
  await el('hideCode').click();
  const revoke=el('devices').getByRole('button',{name:'إلغاء الوصول',exact:true});await revoke.click();await show();assert.equal(await el('actionExpected').inputValue(),'REVOKE '+did);
  await entry.fill('REVOKE another-device');assert.equal(await confirm.isDisabled(),true);await el('actionCancel').click();await close();assert.equal(writes.length,4);
  await revoke.click();await show();await exact('REVOKE '+did);await page.screenshot({path:out+'/support-revoke-'+width+'.png'});await confirm.click();await close();await el('devices').getByText('ملغى',{exact:true}).waitFor();assert.deepEqual(writes[4],{path:'/v1/support/revoke',body:{device:did}});
  assert.equal(writes.length,5);assert.deepEqual(native,[]);assert.deepEqual(errors,[]);assert.deepEqual(external,[]);
  await context.close();
  console.log('PASS '+width+'x'+height+' owner create/suspend/enable; support activation/revoke; clipboard, exact text, cancellation, bounds; five requests only');
 }
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));}
