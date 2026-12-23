#!/usr/bin/env python3
"""RTL retail pricing, stale/live carts and immutable history; after pos-phase2.py."""
import os
import re
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from runpy import run_path
from threading import Barrier
from urllib.error import HTTPError

fixture = Path(__file__).with_name('pos-phase1.py')
f = run_path(str(fixture))
base, schema, db, request, post, check, fdata, cash = (
    f[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'fdata', 'cash')
)
assert f['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'} and 'acceptance' in schema
assert db('SELECT DATABASE()') == [[schema]] and db('SELECT COUNT(*) FROM T_fx_retail_batches') == [['0']]

def login(account='admin'):
    session = run_path(str(fixture))
    session['post']('login', {'username':account,'password':os.environ.get('POS_TEST_PASSWORD','pointofsale')}, session['request']('login'))
    return session

def expect_http(code, action, label):
    try:
        action()
    except HTTPError as exc:
        check(exc.code == code, label)
    else:
        raise AssertionError(f'{label}: expected HTTP {code}')

def rate(currency, value):
    page = owner['request']('purchase-fx')
    data = fdata(page,'purchase-fx-form')
    data.update(currency=currency, rate=value, source_reference=f'POS33 test {currency} {value}')
    owner['post']('purchase-fx/record', data, page)

def source(item, currency='SAR', cost='0.36319612', kind='fixed', margin='50'):
    return owner['post']('fx-retail/source', {'item_id':str(item), 'currency':currency, 'cost':cost,
                        'reference':f'POS33 supplier quote for SKU {item} / one selling unit',
                        'kind':kind, 'margin':margin}, owner['request']('fx-retail'))

def preview(session, ids):
    return session['post']('fx-retail/preview', {'items[]': ids}, session['request']('fx-retail'))

def settings(step, enabled=1):
    return owner['post']('fx-retail/settings', {'step':str(step),'enabled':str(enabled)}, owner['request']('fx-retail'))

def approve(session, page, choices):
    data = fdata(page,'fx-approve-form')
    data.update({f'choice[{k}]':v for k,v in choices.items()})
    return session['post']('fx-retail/approve', data, page)

def open_cart(session, barcode):
    page = session['post']('sales/changeMode', {'mode':'sale'}, session['request']('sales'))
    return session['post']('sales/add', {'item':barcode}, page)

owner, contender, cash_open, held, discount_cashier = (login() for _ in range(5))
a, b = [int(row[0]) for row in db('SELECT item_id FROM T_items ORDER BY item_id LIMIT 2')]
barcode = db(f'SELECT item_number FROM T_items WHERE item_id={a}')[0][0]
location = int(db('SELECT MIN(location_id) FROM T_stock_locations')[0][0])
fixture_items = owner['request']('sales')
sc = f['json_ok'](owner['post']('items/save', {'name':'FX-USD TEST-POS33','category':'TEST-POS33','item_number':'FX33-USD',
      'description':'','tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':1,'qty_per_pack':1,
      'unit_price':600,'cost_price':400,'reorder_level':0,'pack_name':'piece',f'quantity_{location}':10},
      fixture_items), 'USD acceptance item')
c = int(sc['id'])
db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS33','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos33restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS33' AND p.last_name='Restricted';"
   "INSERT INTO T_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group"
   " FROM T_grants g CROSS JOIN T_employees e WHERE g.person_id=1 AND e.username='pos33restricted'"
   " AND g.permission_id IN ('receivings','receivings_stock');")
clerk = login('pos33restricted')
check('fx-retail' not in clerk['request']('receivings'), 'restricted clerk cannot see pricing navigation')
expect_http(403, lambda: clerk['request']('fx-retail'), 'restricted clerk cannot read pricing')
expect_http(403, lambda: clerk['post']('fx-retail/settings', {'step':'10','enabled':'1'}, clerk['request']('receivings')),
            'restricted clerk cannot set pricing')
check('fx-retail' in owner['request']('receivings'), 'authorized page accessible via receiving')
check(db('SELECT rounding_step FROM T_fx_retail_settings') == [['100']], 'default rounding is nearest 100')
before = db('CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_receivings,T_item_quantities,T_inventory')
opening_prices = db('SELECT item_id,unit_price,cost_price FROM T_items ORDER BY item_id')
rate('SAR','413')
source(a)
source(b,currency='YER',cost='450')
source(c,currency='USD',cost='0.40',margin='50')
p = preview(owner, [a,b,c])
check('محلي أو يدوي: لا تغيير' in p and 'لا يوجد سعر صرف سارٍ' in p, 'local stays fixed; missing USD rate is explicit')
rate('USD','1350')
p = preview(owner, [a,b,c])
check('المصدر' in p and '413.00000000 YER' in p and '1350.00000000 YER' in p, 'both rate records visible before publication')
rate('SAR','450')
rate('USD','1200')
expect_http(409, lambda: approve(owner,p,{a:'safe'}), 'changed rate invalidates previous preview')
p = preview(owner,[a,b,c])
check(all(s in p for s in ('213.438254 YER','200 YER','300 YER','530 YER','1200.00000000 YER')),
      'SAR rise and USD fall; rounded down and protected prices both shown')
expect_http(409, lambda: approve(owner,p,{a:'nearest'}), 'crafted below-target nearest choice refused')
settings(10)
p = preview(owner,[a,b,c])
check(all(s in p for s in ('213.438254 YER','210 YER','220 YER','محلي أو يدوي: لا تغيير')), 'nearest 10 preview has 210 / target-preserving 220')
check(db('SELECT item_id,unit_price,cost_price FROM T_items ORDER BY item_id') == opening_prices,
      'rate, source, settings and preview did not publish prices')

# Capture a completed old-price sale to prove a linked return still uses its own receipt.
prior_cart = open_cart(owner, barcode)
prior_tender = owner['post']('sales/addPayment', {'payment_type':cash,'amount_tendered':'200','complete_after_payment':'0'}, prior_cart)
owner['post']('sales/complete',{},prior_tender)
original_sale = int(db('SELECT MAX(sale_id) FROM T_sales')[0][0])
check(f['paid'](original_sale) == 200, 'completed old-price receipt before the new batch')

# Prepare one unpaid active cart and one suspended cart at the old price.
active = open_cart(cash_open, barcode)
discounted = open_cart(discount_cashier, 'FX33-USD')
disc_line = re.search(r'id="cart_(\d+)"', discounted).group(1)
disc_fields = fdata(discounted, f'cart_{disc_line}')
disc_fields.update(price='600', quantity='1', discount='550', discount_type='1', discounted_total='')
discounted = discount_cashier['post'](f'sales/editItem/{disc_line}', disc_fields, discounted)
check('alert-danger' not in discounted, 'fixture applies a valid fixed discount at 600 retail')
held_view = open_cart(held, barcode)
held['post']('sales/suspend',{},held_view)
held_id = int(db('SELECT MAX(sale_id) FROM T_sales WHERE sale_status=1')[0][0])
snap = db(f'SELECT fx_catalog_price,item_unit_price FROM T_sales_items WHERE sale_id={held_id}')
check(snap == [['200.00','200.00']], 'suspended cart stores original catalog version/price')
before_publish = db('CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_receivings,T_item_quantities,T_inventory')

# Two real sessions submit independently prepared previews simultaneously.
other = preview(contender,[a,b,c])
barrier = Barrier(2)
def submit(session, page):
    barrier.wait(timeout=8)
    try:
        return (200, approve(session, page, {a:'safe',c:'safe'}))
    except HTTPError as error:
        return (error.code, '')
with ThreadPoolExecutor(max_workers=2) as pool:
    result = [task.result() for task in [pool.submit(submit, owner,p),pool.submit(submit,contender,other)]]
check(sorted(status for status,_ in result) == [200,409], 'two simultaneous owner approvals publish only once')
check(db(f'SELECT unit_price FROM T_items WHERE item_id IN ({a},{b},{c}) ORDER BY item_id') == [['220.00'],['600.00'],['530.00']],
      'SAR and USD published in opposite directions; YER unchanged')
check(db('CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_receivings,T_item_quantities,T_inventory') == before_publish,
      'publication does not change historical sales, stored draft, payments, stock, or receiving')
check(db('SELECT item_id,cost_price FROM T_items ORDER BY item_id') == [[r[0],r[2]] for r in opening_prices],
      'publication preserves the stock catalog cost-price basis')
winner, win_page = (owner,p) if result[0][0] == 200 else (contender,other)
replay = approve(winner,win_page,{a:'safe',c:'safe'})
check('fx-batch-lines' in replay and db('SELECT COUNT(*) FROM T_fx_retail_batches') == [['1']], 'same approval request replays original batch')
check('FX-USD TEST-POS33' in replay and '200 YER' in replay and '220 YER' in replay
      and 'POS33 supplier quote' not in replay, 'printable shelf list contains only changed retail prices and identifiers')

# A falling price cannot turn an existing fixed discount into a negative sale line.
discounted = discount_cashier['request']('sales')
disc_review = fdata(discounted, 'fx-sale-review-form')
rejected_discount = discount_cashier['post']('sales/reviewRetailPrices', disc_review, discounted)
check('alert-danger' in rejected_discount and 'fx-sale-review' in rejected_discount,
      'stale reprice rejects a fixed discount now greater than the item total')

# Refuse a stale active sale, then require explicit acceptance and re-enter payment.
active = cash_open['post']('sales/addPayment', {'payment_type':cash,'amount_tendered':'200','complete_after_payment':'0'}, active)
check('fx-sale-review' in active and '200.00 YER' in active and '220.00 YER' in active and 'id="add_payment_button"' not in active,
      'stale active cart blocks tender UI and shows old and current prices')
sales_before = f['sales_count']()
check('fx-sale-review' in cash_open['post']('sales/complete',{},active) and f['sales_count']() == sales_before,
      'stale cart cannot be finalized by posting directly')
review = fdata(active,'fx-sale-review-form')
accepted = cash_open['post']('sales/reviewRetailPrices',review,active)
check('fx-sale-review' not in accepted, 'cashier explicitly accepts updated price')
paid = cash_open['post']('sales/addPayment', {'payment_type':cash,'amount_tendered':'220','complete_after_payment':'0'}, accepted)
receipt = cash_open['post']('sales/complete',{},paid)
new_sale = int(db('SELECT MAX(sale_id) FROM T_sales')[0][0])
check(f['sales_count']() == sales_before + 1 and db(f'SELECT item_unit_price FROM T_sales_items WHERE sale_id={new_sale}') == [['220.00']],
      'new sale records approved price')
check(db(f'SELECT item_unit_price FROM T_sales_items WHERE sale_id=1 AND item_id={a}') == [['200.00']],
      'already completed sale still retains old price')
restored = held['post']('sales/unsuspend', {'suspended_sale_id':held_id}, held['request']('sales'))
check('fx-sale-review' in restored and '200.00 YER' in restored and '220.00 YER' in restored,
      'reopened suspended sale still requires review')

# Linked returns use historically recorded prices, not the new catalog price.
ret = owner['post']('sales/changeMode',{'mode':'return'},owner['request']('sales'))
ret = owner['post']('sales/add',{'item':f'POS {original_sale}'},ret)
owner['post']('sales/complete',dict(fdata(ret,'buttons_form'),return_channel='cash',return_confirmed='1',return_reference=''),ret)
return_id = int(db('SELECT MAX(sale_id) FROM T_sales')[0][0])
check(f['paid'](return_id) == -200
      and db(f'SELECT item_unit_price FROM T_sales_items WHERE sale_id={return_id}') == [['200.00']]
      and db(f'SELECT original_sale_id FROM T_pos_linked_returns WHERE return_sale_id={return_id}') == [[str(original_sale)]],
      'linked return after publication refunds the original 200, not 220')

# A legacy direct edit and its undo must not make an old batch reversible.
db(f'UPDATE T_items SET unit_price=229 WHERE item_id={a}; UPDATE T_items SET unit_price=220 WHERE item_id={a}')
b1 = owner['request']('fx-retail/batch/1')
rev = fdata(b1,'fx-reverse-form') | {'reason':'Fixture stale reversal'}
expect_http(409, lambda: owner['post']('fx-retail/reverse/1',rev,b1), 'intervening legacy price revisions block reversing an older batch')
check(db(f'SELECT unit_price FROM T_items WHERE item_id={c}') == [['530.00']], 'failed reversal does not partially revert another product')
rate('USD','1300')
p = preview(owner,[c])
p2 = approve(owner,p,{c:'safe'})
check(db(f'SELECT unit_price FROM T_items WHERE item_id={c}') == [['570.00']], 'second USD batch publishes current rate')
settings(10,0)
p2 = owner['request']('fx-retail/batch/2')
rev = fdata(p2,'fx-reverse-form') | {'reason':'Fixture requested correction'}
owner['post']('fx-retail/reverse/2',rev,p2)
owner['post']('fx-retail/reverse/2',rev,p2)
check(db(f'SELECT unit_price FROM T_items WHERE item_id={c}') == [['530.00']]
      and db('SELECT reverses_batch_id,reason FROM T_fx_retail_batches WHERE reverses_batch_id IS NOT NULL') == [['2','Fixture requested correction']],
      'reverse is compensating, exactly once and available with publication paused')
no_publish = preview(owner,[a])
check('اعتماد الأسعار متوقف' in no_publish and 'اعتماد التغييرات المحددة' not in no_publish,
      'disabled publishing shows readable preview and no publish action')

db(f'UPDATE T_items SET qty_per_pack=12 WHERE item_id={c}')
changed_unit = preview(owner,[c])
check('تغيّرت وحدة البيع' in changed_unit and f'id="fx-choice-{c}"' not in changed_unit,
      'catalog pack change requires explicit replacement source review')

from playwright.sync_api import expect, sync_playwright
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                               args=['--no-proxy-server','--disable-background-networking'])
    for width in [320,390,1280]:
        with browser.new_context(viewport={'width':width,'height':820},has_touch=width<768,is_mobile=width<768,service_workers='block') as context:
            context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
            page = context.new_page()
            page.goto(base+'/login')
            page.locator('#input-username').fill('admin')
            page.locator('input[name=password]').fill('pointofsale')
            page.locator('#submit-button').click()
            response = page.goto(base+'/fx-retail/batch/1',wait_until='load')
            expect(page.locator('#fx-batch-lines')).to_be_visible()
            expect(page.locator('html')).to_have_attribute('dir','rtl')
            check(response.ok and page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'{width}px Arabic owner screen fits viewport')
    browser.close()
