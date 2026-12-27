// Optional, isolated owner/support workspace. This module has no permission
// to publish packages or create customers. Existing support credentials scope
// every query; no hash, credential, activation code or customer records beyond
// device/customer identifiers are ever returned by the inventory.
const ID=/^[a-zA-Z0-9_-]{1,100}$/;
const keys=['customer','customer_after','device_after'];
const validID=v=>v===null||(typeof v==='string'&&ID.test(v));
export function validOverview(v){return v!==null&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).sort().join(',')===keys.join(',')&&keys.every(k=>validID(v[k]))&&(v.customer!==null||v.device_after===null);}
const page=(rows,limit,key)=>({items:rows.slice(0,limit),next:rows.length>limit?rows[limit-1][key]:null});
export async function supportOverview(store,actor,v,now){
  if(!validOverview(v))throw Error('Invalid inventory request');
  const scope=[actor.id,actor.credential_hash,now];
  // Reauthorize the actor inside each bound SQL read, not from caller-supplied
  // customer scope. Even if support is revoked/reassigned after login, SQL
  // fails closed. Fixed projection and size; no SELECT *.
  const customers=await store.all(`SELECT c.id,c.active,c.channel,
    (SELECT count(*) FROM devices d WHERE d.customer_id=c.id) AS device_count,
    (SELECT count(*) FROM devices d WHERE d.customer_id=c.id AND d.active=1 AND d.expires>?) AS active_devices
    FROM customers c JOIN support_accounts a ON a.id=? AND a.credential_hash=? AND a.expires>? AND a.active=1
    AND (a.customer_id IS NULL OR a.customer_id=c.id)
    WHERE (? IS NULL OR c.id>?) ORDER BY c.id LIMIT 51`,now,...scope,v.customer_after,v.customer_after);
  let selected=null,devices=[],releases=[];
  if(v.customer!==null){
    selected=await store.one(`SELECT c.id,c.active,c.channel FROM customers c JOIN support_accounts a ON a.id=? AND a.credential_hash=? AND a.expires>? AND a.active=1 AND (a.customer_id IS NULL OR a.customer_id=c.id)
      WHERE c.id=?`,...scope,v.customer);
    if(!selected)return null;
    devices=await store.all(`SELECT d.id,d.customer_id,d.channel,d.active,d.created,d.expires FROM devices d
      JOIN customers c ON c.id=d.customer_id JOIN support_accounts a ON a.id=? AND a.credential_hash=? AND a.expires>? AND a.active=1 AND (a.customer_id IS NULL OR a.customer_id=c.id)
      WHERE c.id=? AND (? IS NULL OR d.id>?) ORDER BY d.id LIMIT 101`,...scope,v.customer,v.device_after,v.device_after);
  }
  // Support may see published/withdrawn transport metadata, never unpublished
  // publisher material. Scoped operators see only releases within their own
  // channel/visibility and pilot allocation; global support sees history.
  releases=await store.all(`SELECT r.id,r.channel,r.visibility,r.version,r.state,r.expires,
     CASE WHEN h.release_id=r.id THEN 1 ELSE 0 END AS current_head
     FROM releases r LEFT JOIN channel_heads h ON h.release_id=r.id
     JOIN support_accounts a ON a.id=? AND a.credential_hash=? AND a.expires>? AND a.active=1
     WHERE r.state IN ('published','withdrawn')
     AND (a.customer_id IS NULL OR EXISTS(SELECT 1 FROM customers c WHERE c.id=a.customer_id AND c.channel=r.channel
        AND (r.visibility='private' OR r.channel='stable') AND
        (NOT EXISTS(SELECT 1 FROM release_authority ra WHERE ra.release_id=r.id AND ra.scope='pilot')
          OR EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=r.id AND p.customer_id=c.id))))
     AND (? IS NULL OR EXISTS(SELECT 1 FROM customers c WHERE c.id=? AND c.channel=r.channel
        AND (NOT EXISTS(SELECT 1 FROM release_authority ra WHERE ra.release_id=r.id AND ra.scope='pilot')
          OR EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=r.id AND p.customer_id=c.id))))
     ORDER BY r.version DESC,r.id LIMIT 25`,...scope,v.customer,v.customer);
  return {state:'support_overview',mode:'isolated-support',customers:page(customers,50,'id'),selected,devices:page(devices,100,'id'),releases};
}
const html=`<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>إدارة توزيع POS</title><link rel="stylesheet" href="/admin/style.css"><script defer src="/admin/app.js"></script></head><body>
<header><div><p class="eyebrow">نقاط البيع • إدارة التوزيع</p><h1>الأجهزة والتحديثات</h1><p>بيئة تجريبية خاصة، لا وصول إلى المبيعات أو الأرصدة.</p></div><span class="badge">Beta</span></header>
<main><section id="login" class="card"><h2>دخول الإدارة</h2><p>أدخل رمز الدور المؤقت. يبقى في ذاكرة الصفحة فقط ولا يُحفظ في المتصفح.</p><label for="role">نوع الصلاحية</label><select id="role"><option value="support">الدعم والأجهزة</option>__OWNER_OPTION__</select><label for="token">رمز الوصول</label><input id="token" type="password" autocomplete="off" spellcheck="false" maxlength="64" dir="ltr"><button id="connect">دخول</button></section>
<section id="workspace" hidden><div class="toolbar"><div><h2>لوحة الإدارة</h2><p id="scope">بيانات التوزيع المصرح بها</p></div><div><button id="refresh" class="secondary">تحديث القائمة</button> <button id="logout" class="secondary">خروج</button></div></div>
<section class="card"><h3>العملاء</h3><p>اختر العميل لإدارة أجهزته. لا يتم إنشاء عميل أو تغييره من هذه اللوحة.</p><div class="tablewrap"><table><thead><tr><th>العميل</th><th>القناة</th><th>الحالة</th><th>الأجهزة النشطة</th><th></th></tr></thead><tbody id="customers"></tbody></table></div><button id="moreCustomers" class="secondary" hidden>عرض التالي</button></section>
<section id="devicePanel" class="card" hidden><div class="toolbar"><div><h3>أجهزة العميل</h3><p id="selectedCustomer"></p></div><button id="activation">إصدار رمز تفعيل</button></div><p>إلغاء جهاز يمنع تحميل التحديثات، ولا يوقف نقاط البيع المحلية.</p><div class="tablewrap"><table><thead><tr><th>الجهاز</th><th>القناة</th><th>الحالة</th><th>انتهاء الصلاحية</th><th></th></tr></thead><tbody id="devices"></tbody></table></div><button id="moreDevices" class="secondary" hidden>عرض التالي</button>
<div id="activationResult" class="callout" hidden><h4>رمز تفعيل مؤقت</h4><p id="activationExpires"></p><input id="activationCode" dir="ltr" readonly><button id="copyCode" class="secondary">نسخ الرمز</button><button id="hideCode" class="secondary">إخفاء الرمز</button></div></section>
<section class="card"><h3>سجل الإصدارات</h3><p>عرض الإصدارات المتاحة للنطاق. اعتماد الحزم وتوقيعها مستقلان عن لوحة الدعم.</p><div class="tablewrap"><table><thead><tr><th>الكتالوج</th><th>القناة</th><th>النطاق</th><th>الحالة</th><th>انتهاء الصلاحية</th></tr></thead><tbody id="releases"></tbody></table></div></section>
</section><section id="ownerWorkspace" hidden><div class="toolbar"><div><h2>إدارة عملاء المنصة</h2><p>صلاحية المالك المستقلة • تجريبي فقط</p></div><div><button id="ownerRefresh" class="secondary">تحديث</button> <button id="ownerLogout" class="secondary">خروج</button></div></div>
<section class="card"><h3>إضافة عميل تجريبي</h3><p>المعرف ثابت بعد الإنشاء. لا تُحفظ بيانات المحل أو المحاسبة في البوابة.</p><label for="newCustomer">معرف العميل</label><input id="newCustomer" placeholder="stg-customer-shop1" dir="ltr" maxlength="77"><button id="createCustomer">إضافة العميل</button></section>
<section class="card"><h3>العملاء المسجلون</h3><p>إيقاف العميل يمنع الوصول إلى التحديثات فقط، ولا يوقف نظام نقاط البيع المحلي.</p><div class="tablewrap"><table><thead><tr><th>العميل</th><th>القناة</th><th>الوصول</th><th>الأجهزة</th><th></th></tr></thead><tbody id="ownerCustomers"></tbody></table></div><button id="ownerMore" class="secondary" hidden>عرض التالي</button></section>
<section class="card"><h3>سجل إدارة العملاء</h3><div class="tablewrap"><table><thead><tr><th>العميل</th><th>العملية</th><th>الوقت</th></tr></thead><tbody id="ownerAudit"></tbody></table></div></section></section><p id="notice" role="status" aria-live="polite"></p></main><footer>لا تعمل هذه اللوحة على بيانات المحاسبة أو المخزون. لا تحفظ الرموز بعد انتهاء الجلسة.</footer></body></html>`;
const css=`*{box-sizing:border-box}body{margin:0;background:#f3f6f5;color:#18332d;font-family:"Segoe UI",Tahoma,Arial,sans-serif;line-height:1.6}header{background:#0e5e4e;color:white;padding:28px max(24px,calc((100vw - 1120px)/2));display:flex;justify-content:space-between;align-items:center;gap:16px}h1,h2,h3,h4,p{margin:0 0 10px}h1{font-size:clamp(25px,4vw,34px)}h2{font-size:24px}h3{font-size:20px}p{color:#536b64}header p{color:#d8f3e9}.eyebrow{font-size:14px;font-weight:600}.badge{background:#eaf7f0;color:#185c4b;border-radius:20px;padding:7px 15px;font-weight:bold}main{max-width:1120px;margin:24px auto;padding:0 18px}.card{background:white;border:1px solid #d3dfda;border-radius:14px;padding:24px;margin:0 0 18px;box-shadow:0 3px 10px #12332a0a}#login{max-width:600px;margin:36px auto}.toolbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px}input,select{font:inherit;border:1px solid #a5b9b1;border-radius:8px;padding:12px;width:100%;margin:8px 0 12px}button{font:inherit;font-weight:650;color:white;background:#116c57;border:1px solid #116c57;border-radius:8px;padding:11px 17px;cursor:pointer;min-height:44px}button.secondary{color:#145d4d;background:white;border-color:#8caea2}button.danger{background:#fff5f4;color:#a22828;border-color:#e4baba}button:disabled{background:#e6ece9;color:#637770;border-color:#e6ece9;cursor:not-allowed}button:focus-visible,input:focus-visible{outline:3px solid #efa73e;outline-offset:2px}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse;text-align:right;margin:12px 0;white-space:nowrap}th,td{padding:11px 9px;border-bottom:1px solid #e3eae7}th{color:#456259;font-size:14px;background:#f5f9f7}td{font-size:14px}td.mono{max-width:210px}.device-id{font-family:monospace;direction:ltr;display:inline-flex;align-items:center;gap:8px;white-space:nowrap}.device-id button{padding:5px 9px;min-height:32px;font-size:12px}.callout{border:1px solid #75ae9c;background:#edf8f3;padding:16px;margin-top:16px;border-radius:10px}#notice{padding:12px 16px;color:#155b4b;background:white;border-radius:9px;min-height:48px}#notice.error{color:#9e3125;background:#fff3ee}footer{text-align:center;padding:10px 20px;color:#536b64;font-size:13px}[hidden]{display:none!important}@media(max-width:600px){header{padding:22px 18px}.card{padding:15px}main{padding:0 12px}.toolbar{align-items:flex-start}button{padding:10px 12px}.tablewrap{overflow:visible}table,tbody,tr,td{display:block;width:100%;white-space:normal}thead{display:none}tbody tr{border:1px solid #dce7e2;border-radius:10px;margin:9px 0;padding:8px 12px;background:#fbfdfc}td{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:8px 0;border-bottom:1px solid #e5ede9;min-height:36px}td::before{content:attr(data-label);color:#4d6860;font-weight:600;white-space:nowrap}td:last-child{border-bottom:0}td.action{display:block;padding-top:10px}td.action::before{display:none}td.action button{width:100%}td.mono{max-width:none}.device-id button{padding:5px 10px;min-height:36px}td.empty::before{display:none}}`;
const js=`'use strict';
const by=id=>document.getElementById(id), tokenInput=by('token');
let token='',selected=null,customerAfter=null,deviceAfter=null,busy=false,role='support',ownerAfter=null;
const dynamicButtons=()=>document.querySelectorAll('button');
function setBusy(v){busy=v;dynamicButtons().forEach(b=>b.disabled=v);}
function tell(t,error=false){by('notice').textContent=t;by('notice').classList.toggle('error',error);}
function clearCode(){by('activationCode').value='';by('activationResult').hidden=true;by('activationExpires').textContent='';}
function logout(){token='';tokenInput.value='';selected=null;customerAfter=null;deviceAfter=null;clearCode();by('workspace').hidden=true;by('ownerWorkspace').hidden=true;by('login').hidden=false;by('devicePanel').hidden=true;ownerAfter=null;by('newCustomer').value='';['customers','devices','releases','ownerCustomers','ownerAudit'].forEach(x=>by(x).replaceChildren());tell('تم إنهاء جلسة الدعم.');}
window.addEventListener('pagehide',()=>{token='';tokenInput.value='';clearCode();});
const date=v=>Number.isSafeInteger(v)?new Intl.DateTimeFormat('ar',{dateStyle:'medium',timeStyle:'short'}).format(new Date(v*1000)):'—';
function row(values,labels=[]){const tr=document.createElement('tr');values.forEach((val,i)=>{const td=document.createElement('td');td.dataset.label=labels[i]||'';if(!labels[i])td.classList.add('action');if(val instanceof Node)td.append(val);else td.textContent=String(val??'—');tr.append(td);});return tr;}
function deviceLabel(id){const label=document.createElement('span');label.className='device-id';const t=document.createElement('span');t.title=id;t.textContent=id.length>20?id.slice(0,8)+'…'+id.slice(-6):id;label.append(t,button('نسخ',async()=>{try{await navigator.clipboard.writeText(id);tell('تم نسخ معرف الجهاز.');}catch{tell('المعرف الكامل: '+id);}}));return label;}
function button(text,fn,kind='secondary'){const b=document.createElement('button');b.type='button';b.className=kind;b.textContent=text;b.addEventListener('click',()=>{if(!busy)fn();});return b;}
const names={beta:'تجريبية',stable:'مستقرة',published:'منشور',withdrawn:'مسحوب',private:'خاص',public:'عام'};
async function api(path,body,area='support'){const r=await fetch('/v1/'+area+'/'+path,{method:'POST',credentials:'omit',redirect:'error',cache:'no-store',headers:{'Content-Type':'application/json','Authorization':'Bearer '+token},body:JSON.stringify(body)});if(r.status===401){logout();throw Error('انتهت صلاحية الرمز أو أنه غير صالح.');}if(!r.ok)throw Error(r.status===429?'انتظر قليلًا ثم أعد المحاولة.':'تعذرت العملية أو لا توجد صلاحية لهذا النطاق.');return r.json();}
function fill(el,rows){el.replaceChildren(...rows);if(!rows.length)el.append(row(['لا توجد نتائج ضمن النطاق.']));}
async function refresh(){if(busy)return;setBusy(true);try{const r=await api('overview',{customer:selected,customer_after:customerAfter,device_after:deviceAfter});by('login').hidden=true;by('workspace').hidden=false;fill(by('customers'),r.customers.items.map(c=>row([c.id,names[c.channel],c.active?'نشط':'غير نشط',c.active_devices+' من '+c.device_count,button('الأجهزة',()=>{selected=c.id;deviceAfter=null;clearCode();refresh();})],['العميل','القناة','الحالة','الأجهزة النشطة',''])));by('moreCustomers').hidden=!r.customers.next;by('moreCustomers').onclick=()=>{customerAfter=r.customers.next;refresh();};by('devicePanel').hidden=!r.selected;if(r.selected){by('selectedCustomer').textContent=r.selected.id+' • '+names[r.selected.channel];fill(by('devices'),r.devices.items.map(d=>{const tr=row([deviceLabel(d.id),names[d.channel],d.active?(d.expires>Date.now()/1000?'نشط':'منتهي'):'ملغى',date(d.expires),d.active?button('إلغاء الوصول',()=>revoke(d),'danger'):'—'],['الجهاز','القناة','الحالة','انتهاء الصلاحية','']);tr.cells[0].classList.add('mono');tr.dataset.device=d.id;return tr;}));by('moreDevices').hidden=!r.devices.next;by('moreDevices').onclick=()=>{deviceAfter=r.devices.next;refresh();};by('activation').hidden=!r.selected.active;}
fill(by('releases'),r.releases.map(x=>row([x.version,names[x.channel],names[x.visibility],names[x.state]+(x.current_head?' • الحالي':''),date(x.expires)],['الكتالوج','القناة','النطاق','الحالة','انتهاء الصلاحية'])));tell('تم تحديث عرض الإدارة.');}catch(e){tell(e.message||'تعذر الاتصال.',true);}finally{setBusy(false);}}
by('connect').onclick=()=>{const v=tokenInput.value.trim();if(!/^[a-f0-9]{64}$/.test(v)){tell('أدخل رمز دعم صالحًا.',true);return;}token=v;tokenInput.value='';role=by('role').value;if(role==='owner')ownerRefresh();else refresh();};
by('refresh').onclick=()=>{customerAfter=null;deviceAfter=null;refresh();};by('logout').onclick=logout;
const ownerActions={create:'إضافة عميل',suspend:'إيقاف الوصول',enable:'تمكين الوصول'};
async function ownerRefresh(){if(busy)return;setBusy(true);try{const r=await api('overview',{after:ownerAfter},'owner');by('login').hidden=true;by('ownerWorkspace').hidden=false;fill(by('ownerCustomers'),r.customers.items.map(c=>row([c.id,names[c.channel],c.active?'مفعّل':'موقوف',c.device_count,button(c.active?'إيقاف الوصول':'تمكين الوصول',()=>ownerStatus(c),c.active?'danger':'secondary')],['العميل','القناة','الوصول','الأجهزة',''])));fill(by('ownerAudit'),r.recent_audit.map(x=>row([x.customer_id,ownerActions[x.action],date(x.at)],['العميل','العملية','الوقت'])));by('ownerMore').hidden=!r.customers.next;by('ownerMore').onclick=()=>{ownerAfter=r.customers.next;ownerRefresh();};tell('تم تحديث إدارة العملاء.');}catch(e){tell(e.message,true);}finally{setBusy(false);}}
by('ownerRefresh').onclick=()=>{ownerAfter=null;ownerRefresh();};by('ownerLogout').onclick=logout;
by('createCustomer').onclick=async()=>{const customer=by('newCustomer').value.trim();if(busy||!/^stg-customer-[a-z0-9][a-z0-9_-]{0,63}$/.test(customer)){tell('استخدم معرفًا تجريبيًا يبدأ بـ stg-customer-.',true);return;}const confirmText='CREATE '+customer;if(prompt('اكتب '+confirmText+' لتأكيد إنشاء عميل تجريبي')!==confirmText)return;setBusy(true);try{await api('customer-create',{customer,confirm:confirmText},'owner');by('newCustomer').value='';ownerAfter=null;}catch(e){tell(e.message,true);return;}finally{setBusy(false);}ownerRefresh();};
async function ownerStatus(c){if(busy)return;const active=!c.active,confirmText=(active?'ENABLE ':'SUSPEND ')+c.id;if(prompt('اكتب '+confirmText+' لتأكيد '+(active?'تمكين':'إيقاف')+' وصول العميل للتحديثات')!==confirmText)return;setBusy(true);try{await api('customer-status',{customer:c.id,active,expected_active:Boolean(c.active),confirm:confirmText},'owner');}catch(e){tell(e.message,true);return;}finally{setBusy(false);}ownerRefresh();}

by('activation').onclick=async()=>{if(!selected||busy||!confirm('إصدار رمز تفعيل مؤقت للعميل '+selected+'؟'))return;setBusy(true);clearCode();try{const r=await api('activation',{customer:selected,replace:null});by('activationCode').value=r.code;by('activationExpires').textContent='ينتهي في '+date(r.expires);by('activationResult').hidden=false;tell('تم إصدار رمز تفعيل لمرة واحدة.');}catch(e){tell(e.message,true);}finally{setBusy(false);}};
by('hideCode').onclick=clearCode;by('copyCode').onclick=async()=>{try{await navigator.clipboard.writeText(by('activationCode').value);tell('تم نسخ الرمز. لا تشاركه إلا مع العميل المحدد.');}catch{by('activationCode').select();tell('حدد الرمز وانسخه يدويًا.');}};
async function revoke(d){if(busy||d.customer_id!==selected||!confirm('هل تريد إلغاء صلاحية تنزيل التحديثات لهذا الجهاز المحدد؟ سيواصل البيع محليًا.'))return;if(prompt('اكتب إلغاء للتأكيد')!=='إلغاء')return;setBusy(true);try{await api('revoke',{device:d.id});tell('تم إلغاء الوصول.');}catch(e){tell(e.message,true);return;}finally{setBusy(false);}deviceAfter=null;refresh();}
`;
const csp="default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'; object-src 'none'";
export function supportAdminAsset(path,ownerUI=false){
 const assets={'/admin':[html.replace('__OWNER_OPTION__',ownerUI===true?'<option value="owner">إدارة العملاء (المالك)</option>':''),'text/html; charset=utf-8'],'/admin/app.js':[js,'text/javascript; charset=utf-8'],'/admin/style.css':[css,'text/css; charset=utf-8']};
 const a=Object.hasOwn(assets,path)?assets[path]:null;
 if(!a)return null;
 return new Response(a[0],{headers:{'Content-Type':a[1],'Cache-Control':'no-store','Content-Security-Policy':csp,'X-Content-Type-Options':'nosniff','Referrer-Policy':'no-referrer','X-Frame-Options':'DENY','Permissions-Policy':'camera=(), microphone=(), geolocation=()'}});
}
