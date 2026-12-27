from playwright.sync_api import sync_playwright
from pathlib import Path
import os
origin='https://127.0.0.1:19489';d=Path(os.getenv('POS_ADMIN_TEST_OUTPUT','/tmp/pos-admin-layout-next'));d.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 b=p.chromium.launch(**({'executable_path':os.environ['POS_TEST_CHROMIUM']} if os.getenv('POS_TEST_CHROMIUM') else {}),args=['--no-sandbox'])
 c=b.new_context(ignore_https_errors=True,viewport={'width':1366,'height':900});page=c.new_page();errs=[];outside=[];page.on('pageerror',lambda e:errs.append(str(e)));page.on('request',lambda r:outside.append(r.url) if not r.url.startswith(origin) else None)
 page.goto(origin+'/admin');page.fill('#token','a'*64);page.click('#connect');page.wait_for_selector('#workspace:not([hidden])');assert page.locator('#customers tr').count()==3
 assert page.locator('#customersView').is_visible() and page.locator('#devicesView').is_hidden() and page.locator('#releasesView').is_hidden()
 page.click('#supportDevicesNav');assert page.locator('#deviceEmpty').is_visible() and page.locator('#customersView').is_hidden();page.click('#chooseCustomer');assert page.locator('#customersView').is_visible()
 page.click('#supportReleasesNav');assert page.locator('#releasesView').is_visible() and page.locator('#customersView').is_hidden() and page.locator('#devicesView').is_hidden();page.click('#supportCustomersNav')
 page.locator('#customers tr').filter(has_text='STORE-001').get_by_role('button',name='الأجهزة').click();page.wait_for_selector('#devicePanel:not([hidden])');assert page.locator('#devices tr').count()==2
 page.screenshot(path=str(d/'admin-desktop-synthetic.png'),full_page=True)
 page.once('dialog',lambda dlg:dlg.accept());page.click('#activation');page.wait_for_selector('#activationResult:not([hidden])');assert len(page.input_value('#activationCode'))==64;page.click('#supportReleasesNav');assert page.input_value('#activationCode')=='' and page.locator('#activationResult').is_hidden();page.click('#supportDevicesNav');assert page.locator('#devicePanel').is_visible()
 dialogs=[];page.on('dialog',lambda dlg: (dialogs.append(dlg.type), dlg.accept('إلغاء') if dlg.type=='prompt' else dlg.accept())[1]);page.locator('#devices tr[data-device="'+'a'*64+'"]').get_by_role('button',name='إلغاء الوصول').click();page.locator('#devices .danger').wait_for(state='detached');assert dialogs==['confirm','prompt']
 page.click('#logout');assert page.locator('#workspace').is_hidden();assert page.evaluate('localStorage.length===0&&sessionStorage.length===0')
 page.set_viewport_size({'width':390,'height':844});page.fill('#token','a'*64);page.click('#connect');page.wait_for_selector('#workspace:not([hidden])');page.locator('#customers tr').filter(has_text='STORE-001').get_by_role('button',name='الأجهزة').click();page.wait_for_selector('#devicePanel:not([hidden])');assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth');assert page.locator('#customersView').is_hidden() and page.locator('#releasesView').is_hidden();page.screenshot(path=str(d/'admin-mobile-synthetic.png'),full_page=True)
 for width in (320,390,760):
  page.set_viewport_size({'width':width,'height':844});assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
  page.click('#supportCustomersNav');assert page.locator('#customersView').is_visible();page.click('#supportDevicesNav');assert page.locator('#devicePanel').is_visible();page.click('#supportReleasesNav');assert page.locator('#releasesView').is_visible()
  assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
 assert not errs,errs;assert not outside,outside
 b.close()
 print('PASS desktop/mobile UI, real local gateway fixture, activation + explicit revoke confirmation, no storage/no external requests, no JS errors.')
