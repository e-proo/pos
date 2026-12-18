#!/usr/bin/env python3
"""Manual purchase FX acceptance; run after pos-phase2.py on the same isolated fixture."""
import os
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

fx = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, request, post, check, fdata = (
    fx[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'fdata')
)
assert fx['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'}
assert 'acceptance' in schema and db('SELECT DATABASE()') == [[schema]]
assert db('SELECT COUNT(*) FROM T_purchase_fx_rates') == [['0']]
post('login', {'username': os.environ.get('POS_TEST_USERNAME', 'admin'),
               'password': os.environ.get('POS_TEST_PASSWORD', 'pointofsale')}, request('login'))
tables = 'T_items,T_item_quantities,T_inventory,T_receivings,T_sales,T_sales_items,T_sales_payments'
before = db('CHECKSUM TABLE ' + tables)
check('purchase-fx' in request('receivings'), 'authorized menu links to rates')
page = request('purchase-fx')
check('أسعار صرف الشراء' in page and 'Asia/Aden' in page and 'YER' in page, 'Arabic currency screen with local store timezone')
fields = fdata(page, 'purchase-fx-form')
fields.update(currency='SAR', rate='٤١٣٫٥', source_reference='FX-TEST-01')
saved = post('purchase-fx/record', fields, page)
check('حُفظ سعر الصرف' in saved and '413.50000000' in saved, 'entered manual SAR rate through the form')
post('purchase-fx/record', fields, saved)
check(db('SELECT currency_code,yer_per_unit,source_reference FROM T_purchase_fx_rates') ==
      [['SAR', '413.50000000', 'FX-TEST-01']], 'Arabic decimal normalization and duplicate submission prevention')
for code, changes in [(409, {'rate':'415'}), (422, {'currency':'YER'}),
                      (422, {'effective_at':'2099-01-01T00:00'})]:
    page = request('purchase-fx')
    data = dict(fields, **changes)
    try:
        post('purchase-fx/record', data, page)
    except HTTPError as exc:
        check(exc.code == code, f'denied invalid or conflicting request: {code}')
    else:
        raise AssertionError(f'expected {code}')
page = request('purchase-fx')
data = fdata(page, 'purchase-fx-form')
data.update(currency='USD', rate='1350', source_reference='FX-TEST-02')
post('purchase-fx/record', data, page)
check(db('SELECT currency_code,yer_per_unit FROM T_purchase_fx_rates ORDER BY rate_id') ==
      [['SAR','413.50000000'], ['USD','1350.00000000']], 'SAR and USD rates are independent')
check(db('CHECKSUM TABLE ' + tables) == before, 'manual quote leaves prices, stock, receivings and sales unchanged')
# Synthetic receiving clerk can use the register but cannot read or write the rate ledger.
db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS32','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos32restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS32' AND p.last_name='Restricted';"
   "INSERT INTO T_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group"
   " FROM T_grants g CROSS JOIN T_employees e WHERE g.person_id=1 AND e.username='pos32restricted'"
   " AND (g.permission_id IN ('receivings','receivings_stock'));")
clerk = run_path(str(Path(__file__).with_name('pos-phase1.py')))
clerk['post']('login', {'username':'pos32restricted','password':'pointofsale'}, clerk['request']('login'))
register = clerk['request']('receivings')
check('register_wrapper' in register and 'purchase-fx' not in register, 'receiving clerk cannot see rates navigation')
for method, route in [('request', 'purchase-fx'), ('post', 'purchase-fx/record')]:
    try:
        if method == 'request':
            clerk[method](route)
        else:
            clerk[method](route, data, register)
    except HTTPError as exc:
        check(exc.code == 403, f'receiving clerk denied {method}')
    else:
        raise AssertionError(f'clerk access unexpectedly allowed: {method}')
check(db('SELECT COUNT(*) FROM T_purchase_fx_rates') == [['2']], 'denied access did not record a rate')


from playwright.sync_api import expect, sync_playwright
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                               args=['--no-proxy-server', '--disable-background-networking'])
    for width in [320, 390, 1280]:
        with browser.new_context(viewport={'width': width, 'height': 820}, has_touch=width < 768,
                                 is_mobile=width < 768, service_workers='block') as context:
            context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
            page = context.new_page()
            page.goto(base + '/login')
            page.locator('#input-username').fill('admin')
            page.locator('input[name=password]').fill('pointofsale')
            page.locator('#submit-button').click()
            response = page.goto(base + '/purchase-fx', wait_until='load')
            expect(page.locator('#purchase-fx-form')).to_be_visible()
            expect(page.locator('html')).to_have_attribute('dir', 'rtl')
            check(response.ok and page.evaluate('document.documentElement.scrollWidth <= innerWidth'),
                  f'{width}px Arabic rate form fits viewport')
    browser.close()
