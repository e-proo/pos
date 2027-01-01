#!/usr/bin/env python3
"""Exercise ready and unit-changed pricing rows, isolated browser fixture only."""
import os
from pathlib import Path
from runpy import run_path
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect
from decimal import Decimal
h=run_path(str(Path(__file__).with_name('pos-phase1.py')))
db,get,post,check,ok,form=(h[k] for k in ('db','request','post','check','json_ok','fdata'))
base,schema=h['base'],h['schema']
assert schema.startswith(('pos_units_', 'pos_acceptance', 'ospos_acceptance', 'pos_fx_')) and db('SELECT DATABASE()')==[[schema]] and h['urlsplit'](base).hostname=='127.0.0.1'
post('login',{'username':'admin','password':'pointofsale'},get('login'))
locale=get('config')
settings=form(locale,'locale_config_form')
settings.update(language='ar-EG:arabic',number_locale='en_US',currency_code='YER',currency_symbol='ر.ي',
                currency_decimals='0',quantity_decimals='0',tax_decimals='2',cash_decimals='0',timezone='Asia/Aden')
settings.pop('date_or_time_format',None)
ok(post('config/saveLocale',settings,locale),'Arabic / YER fixture')
def rate(x):
 page=get('purchase-fx'); fields=form(page,'purchase-fx-form'); fields.update(currency='SAR',rate=x,source_reference='FX-VERIFY-'+uuid4().hex[:12]);post('purchase-fx/record',fields,page)
def item(name,local,sell,sar):
 page=get('items/view')
 fields={'name':name,'category':'','description':'','tax_names[]':[''],'tax_percents[]':[''],'cost_price':local,'unit_price':sell,'qty_per_pack':'1','pack_name':'piece','reorder_level':'0','receiving_quantity':'1','fx_card_cost':sar,'fx_card_currency':'SAR','fx_card_revision':'0'}
 return int(ok(post('items/save',fields,page),'fixture saved')['id'])
rate('450')
name='FX-33-'+uuid4().hex[:6]; otherName='FX-OTHER-'+uuid4().hex[:6]
cid=item(name,'14400','15000','33'); other=item(otherName,'3000','3200','7')
print('Source rows:',db(f'SELECT s.item_id,s.currency_code,s.source_cost,s.margin_target,i.cost_price,i.unit_price FROM T_fx_retail_sources s JOIN T_items i ON i.item_id=s.item_id WHERE s.item_id IN ({cid},{other})'))
blocked_name='FX-BLOCKED-'+uuid4().hex[:6]
blocked=item(blocked_name,'100','300','1')
db(f"UPDATE T_items SET pack_name='كرتون' WHERE item_id={blocked}")
rate('500')
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
 for width in (390,768,1267,1472,1920):
  context=browser.new_context(viewport={'width':width,'height':900})
  page=context.new_page();page.set_default_timeout(12000)
  page.goto(base+'/login');page.locator('#input-username').fill('admin');page.locator('[name=password]').fill('pointofsale');page.locator('#submit-button').click();page.wait_for_url('**/home')
  # Direct preview allows exact selected rows independent of queue pagination.
  page.goto(base+'/fx-retail?currency=SAR')
  if not page.locator(f'[popovertarget="fx-action-{cid}"]').is_visible() or not page.locator('#fx-review-table tbody tr').filter(has_text=blocked_name).is_visible():
   # queue may have more than 50 rows; request exact IDs through real POST with session csrf.
   page.evaluate("""([a,b,c])=>{const f=document.createElement('form');f.method='POST';f.action='/fx-retail/preview';const t=document.querySelector('input[name*=csrf]');if(t){const x=t.cloneNode();f.append(x)}for(const id of [a,b,c]){const n=document.createElement('input');n.name='items[]';n.value=id;f.append(n)}document.body.append(f);f.submit()}""",[cid,other,blocked]);page.wait_for_url('**/fx-retail/preview')
  page.locator('#fx-review-table').wait_for()
  block=page.locator('#fx-review-table tbody tr').filter(has_text=blocked_name).first
  expect(block).to_be_visible()
  status=block.locator('.fx-review-status')
  expect(status.locator('summary')).to_contain_text('تغيّرت الوحدة')
  assert block.locator('.fx-review-trigger').count()==0
  dims=block.evaluate("el=>({h:el.getBoundingClientRect().height,w:el.cells[1].getBoundingClientRect().width})")
  print('BLOCKED',width,dims)
  if width>=768: assert dims['h']<150 and dims['w']>=140,dims
  assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+2'),width
  status.locator('summary').click()
  expect(status.locator('p')).to_be_visible()
  expect(status.locator('p')).to_contain_text('اعتمد مصدر التكلفة')
  expect(status.get_by_role('link',name='مراجعة المصدر')).to_be_visible()
  status.locator('summary').click()
  if width==1472 and os.environ.get('POS_FX_SCREENSHOT'): page.screenshot(path=os.environ['POS_FX_SCREENSHOT'],full_page=False)
  for item_id, expected, replacement in [(cid,'17100','16500'),(other,'3700','3500')]:
   trigger=page.locator(f'[popovertarget="fx-action-{item_id}"]')
   row=trigger.locator('xpath=ancestor::tr')
   expect(row.locator('.fx-review-source')).to_contain_text('× 500')
   txt=row.inner_text();print(width,item_id,txt.replace('\n',' | '))
   assert replacement in txt,txt
   trigger.click()
   panel=page.locator(f'#fx-action-{item_id}')
   expect(panel).to_be_visible()
   expect(panel.locator('button').filter(has_text=expected+' YER').first).to_be_visible()
   print('correct action value',panel.locator('select option[value=safe]').inner_text())
   panel.locator('button').filter(has_text=expected+' YER').first.click()
  assert db(f'SELECT item_id,unit_price FROM T_items WHERE item_id IN ({cid},{other}) ORDER BY item_id')==[[str(cid),'15000.00'],[str(other),'3200.00']]
  if width==1472:
   status.locator('summary').click()
   status.get_by_role('link',name='مراجعة المصدر').click()
   expect(page.locator('#fx-cost-source')).to_be_visible()
   expect(page.locator('#fx-cost-source')).to_contain_text(blocked_name)
  context.close()
 browser.close()
print('PASS real same-source 33 SAR -> 16500 replacement, 17100 safe; adjacent item independently 3700; selections do not publish.')
