from playwright.sync_api import sync_playwright
from pathlib import Path
import os
origin='https://127.0.0.1:19490';d=Path(os.getenv('POS_ADMIN_TEST_OUTPUT','/tmp/pos-admin-layout-next'));d.mkdir(parents=True,exist_ok=True);customer='stg-customer-demo'
with sync_playwright() as p:
 b=p.chromium.launch(**({'executable_path':os.environ['POS_TEST_CHROMIUM']} if os.getenv('POS_TEST_CHROMIUM') else {}),args=['--no-sandbox'])
 c=b.new_context(ignore_https_errors=True,viewport={'width':1366,'height':900});page=c.new_page();errs=[];outside=[];page.on('pageerror',lambda e:errs.append(str(e)));page.on('request',lambda r:outside.append(r.url) if not r.url.startswith(origin) else None)
 page.goto(origin+'/admin');page.select_option('#role','owner');page.fill('#token','f'*64);page.click('#connect');page.wait_for_selector('#ownerWorkspace:not([hidden])');assert page.locator('#ownerCustomers tr').count()==1
 assert page.locator('#ownerCustomersView').is_visible() and page.locator('#ownerCreateView').is_hidden() and page.locator('#ownerAuditView').is_hidden()
 page.click('#ownerCreateNav');assert page.locator('#ownerCreateView').is_visible() and page.locator('#ownerCustomersView').is_hidden();page.fill('#newCustomer',customer);page.once('dialog',lambda dlg:dlg.accept('CREATE '+customer));page.click('#createCustomer');row=page.locator('#ownerCustomers tr').filter(has_text=customer);row.wait_for();assert 'مفعّل' in row.inner_text()
 page.once('dialog',lambda dlg:dlg.accept('SUSPEND '+customer));row.get_by_role('button',name='إيقاف الوصول').click();row.get_by_role('button',name='تمكين الوصول').wait_for();assert 'موقوف' in row.inner_text()
 page.once('dialog',lambda dlg:dlg.accept('ENABLE '+customer));row.get_by_role('button',name='تمكين الوصول').click();row.get_by_role('button',name='إيقاف الوصول').wait_for();assert 'مفعّل' in row.inner_text()
 page.click('#ownerAuditNav');assert page.locator('#ownerAuditView').is_visible() and page.locator('#ownerCustomersView').is_hidden() and page.locator('#ownerCreateView').is_hidden();assert page.locator('#ownerAudit tr').count()==3
 page.screenshot(path=str(d/'owner-admin-desktop-synthetic.png'),full_page=True)
 page.set_viewport_size({'width':390,'height':844});assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth');page.screenshot(path=str(d/'owner-admin-mobile-synthetic.png'),full_page=True)
 for width in (320,390,760):
  page.set_viewport_size({'width':width,'height':844});assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
  page.click('#ownerCreateNav');assert page.locator('#ownerCreateView').is_visible();page.click('#ownerCustomersNav');assert page.locator('#ownerCustomersView').is_visible();page.click('#ownerAuditNav');assert page.locator('#ownerAuditView').is_visible()
  assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
 page.click('#ownerLogout');assert page.locator('#ownerWorkspace').is_hidden();assert page.evaluate('localStorage.length===0&&sessionStorage.length===0');assert not errs,errs;assert not outside,outside;b.close()
 print('PASS actual owner UI on desktop/mobile in disposable local staging: create, suspend, enable, audit, no persistence or external requests.')
