#!/usr/bin/env python3
"""Opening debt through real customer pages on disposable loopback POS."""
import os
import re
from pathlib import Path
from runpy import run_path
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, check = (h[k] for k in ('base','schema','db','check'))
assert h['urlsplit'](base).hostname == '127.0.0.1'
assert schema.startswith(('pos_units_', 'ospos_acceptance', 'pos_acceptance', 'pos_opening_')) and db('SELECT DATABASE()') == [[schema]]
request, post, fdata, json_ok = (h[k] for k in ('request','post','fdata','json_ok'))
post('login', {'username':'admin','password':'pointofsale'}, request('login'))
locale = request('config')
settings = fdata(locale,'locale_config_form')
settings.update(language='ar-EG:arabic',number_locale='en_US',currency_code='YER',currency_symbol='ر.ي',
                currency_decimals='0',quantity_decimals='0',tax_decimals='2',cash_decimals='0',timezone='Asia/Aden')
settings.pop('date_or_time_format',None)
json_ok(post('config/saveLocale',settings,locale),'Arabic / YER fixture')
suffix=uuid4().hex[:10]
name='Opening-'+suffix
fields=fdata(request('customers/view'),'customer_form')
fields.update(first_name=name,last_name='Test')
cid=int(json_ok(post('customers/save',fields,request('customers')),'new synthetic customer')['id'])
counts=lambda: db('SELECT (SELECT COUNT(*) FROM T_sales),(SELECT COUNT(*) FROM T_sales_payments),(SELECT COUNT(*) FROM T_inventory),(SELECT COUNT(*) FROM T_pos_cash_movements)')
before=counts()
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    for width in (390,1280):
        context=browser.new_context(viewport={'width':width,'height':900})
        context.route('**/*',lambda route: route.continue_() if route.request.url.startswith((base+'/','blob:','data:')) else route.abort())
        page=context.new_page();page.set_default_timeout(12000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.goto(base+'/login');page.locator('#input-username').fill('admin');page.locator('[name=password]').fill('pointofsale');page.locator('#submit-button').click();page.wait_for_url('**/home')
        page.goto(base+'/customers')
        expect(page.locator('a[href$="opening-balances"]').first).to_be_visible()
        if width==390:
            page.locator('a[href$="opening-balances"]').first.click()
            search=page.locator('#opening-customer-search')
            # The exact packaged scripts may initialise after first paint.
            expect(search).to_have_class(re.compile(r'ui-autocomplete-input'))
            with page.expect_response(lambda r: 'customers/suggest' in r.url) as response:
                search.fill(name)
            assert response.value.ok
            page.locator('.ui-autocomplete:visible .ui-menu-item').first.click()
            expect(page.locator('#opening-customer_id')).to_have_value(str(cid))
            check(page.locator('#opening-bulk').count()==1,'bulk import separate from manual form')
        page.goto(base+f'/customers/profile/{cid}')
        page.locator('a[href*="opening-balances?customer="]').click()
        expect(page.locator('.opening-selected')).to_contain_text(name)
        check(page.locator('#opening-customer_id').input_value()==str(cid),f'{width}px selected customer from profile')
        check(page.evaluate('document.documentElement.scrollWidth <= innerWidth+2'),f'{width}px no page overflow')
        page.locator('#opening-amount').fill('٥٠٬٠٠٠')
        if os.environ.get('POS_OPENING_SCREENSHOTS'): page.screenshot(path=f'/tmp/pos87-opening-{width}.png',full_page=True)
        if width==390:
            page.locator('#opening-amount').fill('7.25')
            page.locator('#opening-manual button[type=submit]').click()
            expect(page.locator('.alert-danger')).to_contain_text('مبلغًا موجبًا')
            expect(page.locator('#opening-amount')).to_have_value('7.25')
            page.locator('#opening-amount').fill('٥٠٬٠٠٠')
        page.locator('#opening-manual button[type=submit]').click()
        expect(page.locator('.opening-total')).to_contain_text('50,000')
        expect(page.locator('.opening-review-row')).to_contain_text('رصيد مجمّع')
        check(db(f'SELECT COUNT(*) FROM T_customer_opening_balances WHERE customer_id={cid}')==[['0']],'preview makes no write')
        page.locator('a[href*="edit="]').click()
        expect(page.locator('#opening-amount')).to_have_value('٥٠٬٠٠٠')
        page.locator('#opening-manual button[type=submit]').click()
        if width==1280:
            if os.environ.get('POS_OPENING_SCREENSHOTS'): page.screenshot(path='/tmp/pos87-review.png',full_page=True)
            page.locator('[name=confirmed]').check()
            page.locator('.opening-approve button[type=submit]').click()
            expect(page.locator('.opening-status')).to_be_visible()
            check(db(f'SELECT source_ref,original_due,due_date IS NULL FROM T_customer_opening_balances WHERE customer_id={cid}')==[['OPENING','50000.00','1']],'exact opening debt recorded once')
            page.locator('a[href*="customers/statement/"]').last.click()
            expect(page.locator('.customer-balance-hero')).to_contain_text('50,000')
            page.locator('a[href*="opening-balances?customer="]').click()
            page.locator('#opening-amount').fill('50000')
            page.locator('#opening-manual button[type=submit]').click()
            expect(page.locator('.alert-danger')).to_contain_text('مسجّل')
            check(db(f'SELECT COUNT(*) FROM T_customer_opening_balances WHERE customer_id={cid}')==[['1']],'duplicate consolidated balance denied')
        check(not errors,f'{width}px no JS exceptions',errors)
        context.close()
    browser.close()
check(counts()==before,'opening debt does not change sales, payment, stock or drawer')

# Keep the original owner-only rule: a customer/report reader is not an owner.
username='open'+suffix
db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   f" VALUES('{username}','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   f" SELECT '{username}',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   f" CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='{username}';"
   "INSERT INTO T_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group"
   f" FROM T_grants g CROSS JOIN T_employees e WHERE g.person_id=1 AND e.username='{username}'"
   " AND g.permission_id IN ('customers','reports_sales');")
restricted=run_path(str(Path(__file__).with_name('pos-phase1.py')))
restricted['post']('login',{'username':username,'password':'pointofsale'},restricted['request']('login'))
check('opening-balances?customer=' not in restricted['request'](f'customers/profile/{cid}'),'restricted reader sees no create-opening shortcut')
from urllib.error import HTTPError
for path, payload in [('opening-balances',None),('opening-balances/preview',{'customer_id':cid,'amount':'50000'}),('opening-balances/approve',{'key':'x','confirmed':'yes'})]:
    try:
        restricted['request'](path) if payload is None else restricted['post'](path,payload)
    except HTTPError as error:
        check(error.code==403,'restricted role denied '+path,error.code)
    else:
        check(False,'restricted role denied '+path)
