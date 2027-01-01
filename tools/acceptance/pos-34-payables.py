#!/usr/bin/env python3
"""POS-34 payment HTTP acceptance against a prepared synthetic DB; no business data."""
import datetime as dt
import json
import os
import re
import secrets
from concurrent.futures import ThreadPoolExecutor
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from zoneinfo import ZoneInfo

helper = Path(__file__).with_name('pos-phase1.py')
env = run_path(str(helper))
base, schema, db, request, post, check, fdata, json_ok = (
    env[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'fdata', 'json_ok')
)
assert env['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'}
assert 'acceptance' in schema and db('SELECT DATABASE()') == [[schema]]
assert db('SELECT COUNT(*) FROM T_purchase_supplier_payments') == [['0']]
user = os.environ.get('POS_TEST_USERNAME', 'admin')
password = os.environ.get('POS_TEST_PASSWORD', 'pointofsale')


def login(ctx):
    ctx['post']('login', {'username': user, 'password': password}, ctx['request']('login'))


def deny(code, action, label):
    try:
        action()
    except HTTPError as e:
        check(e.code == code, label, e.code)
    else:
        raise AssertionError(label)


login(env)
now = dt.datetime.now(ZoneInfo('Asia/Aden'))
today = now.strftime('%Y-%m-%d')
opening = max(now.replace(hour=0, minute=0, second=0, microsecond=0), now - dt.timedelta(minutes=1))
cash_start = opening.strftime('%Y-%m-%d %H:%M:%S')
supplier_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country',
                                 'comments','gender','agency_name','category','account_number','tax_id'), '')
supplier_fields.update(first_name='POS34',last_name='Supplier',company_name='POS34 Payment Fixture')
supplier = int(json_ok(post('suppliers/save',supplier_fields,request('suppliers')), 'opened synthetic supplier')['id'])


def invoice_fixture(ref, currency='SAR', original='100', historical='41300', rate='413', status='posted'):
    # Use only real schema columns and satisfy immutable header constraints without introducing stock in this focused acceptance.
    names = {row[0] for row in db('SHOW COLUMNS FROM T_purchase_currency_invoices')}
    values = {'invoice_reference': f"'{ref}'", 'supplier_id': str(supplier), 'invoice_date': f"'{today}'",
              'invoice_total': original, 'historical_yer_total': historical, 'currency_code': f"'{currency}'",
              'status': f"'{status}'", 'yer_per_unit': rate, 'recorded_at': 'NOW()', 'recorded_by': '1',
              'posted_at': 'NOW()', 'request_key': f"'{secrets.token_hex(24)}'",
              'request_signature': f"'{secrets.token_hex(32)}'"}
    used = {k:v for k,v in values.items() if k in names}
    db(f"INSERT INTO T_purchase_currency_invoices ({','.join(used)}) VALUES({','.join(used.values())})")
    iid = int(db(f"SELECT invoice_id FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'")[0][0])
    return iid, f'supplier-payables/invoice/{iid}'


stock_tables = 'T_items,T_item_quantities,T_inventory,T_receivings,T_sales,T_sales_items,T_sales_payments,T_expenses'
before = db('CHECKSUM TABLE ' + stock_tables)
iid, path = invoice_fixture('POS34-SAR')
check('supplier-payables' in request('receivings') and 'POS34-SAR' in request('supplier-payables'), 'supplier payables linked from Arabic receiving')
page = request(path)
form = fdata(page, 'supplier-payment-form')
check('لم تُفتح ذمة لهذه الفاتورة' in page, 'posted invoice has no payable before explicit enrollment')
pay40 = dict(form, invoice_amount='٤٠', payment_amount='18000', payment_method='bank', payment_currency='YER', reference='BANK-40')
deny(409, lambda: post(path + '/pay', pay40, page), 'payment before enrollment denied')
opened = post(path + '/open', pay40, page)
check('سند صرف للمورد' in opened and '18000.0000 YER' in opened and today in opened, 'opening plus first partial payment produced dated Arabic voucher')
opened = post(path + '/open', pay40, opened)
check(db(f'SELECT COUNT(*) FROM T_purchase_supplier_payments WHERE invoice_id={iid}') == [['1']], 'opening replay creates no extra allocation')
check(db(f'SELECT invoice_amount, actual_yer_amount, historical_yer_amount, cash_up_id FROM T_purchase_supplier_payments WHERE invoice_id={iid}') ==
      [['40.0000', '18000.0000', '16520.0000', 'NULL']], 'first paid 40 SAR retains historical 16520 YER; bank bypasses drawer')
page = request(path)
check('60.0000 SAR' in page, 'remaining payable is 60 SAR')
form = fdata(page, 'supplier-payment-form')
f = dict(form, invoice_amount='60.0001', payment_amount='25200', payment_method='bank', payment_currency='YER', reference='TOO-HIGH')
deny(409, lambda: post(path + '/pay', f, page), 'overpayment rejected atomically')
f = dict(f, invoice_amount='60', payment_currency='USD', payment_amount='66', actual_yer_amount='25200')
deny(409, lambda: post(path + '/pay', f, page), 'third-currency payment not silently accepted')
deny(409, lambda: post(path + '/pay', dict(f, payment_currency='SAR', payment_amount='60', payment_method='cash'), page), 'foreign cash cannot debit YER drawer')

cashup = {'open_date': cash_start, 'close_date': cash_start,
          'open_amount_cash':'30000','transfer_amount_cash':'0','closed_amount_cash':'0','closed_amount_due':'0',
          'closed_amount_card':'0','closed_amount_check':'0','description':'POS34 synthetic drawer'}
drawer = int(json_ok(post('cashups/save', cashup, request('cashups/view')), 'opened synthetic YER drawer')['id'])
drawer_page = f'cashups/view/{drawer}'
close_before = fdata(request(drawer_page), 'cashups_edit_form')
page = request(path)
form = fdata(page, 'supplier-payment-form')
pay60 = dict(form, invoice_amount='60', payment_amount='25200', payment_method='cash', payment_currency='YER', cash_up_id=drawer, reference='CASH-60')
voucher = post(path + '/pay', pay60, page)
check('25200.0000 YER' in voucher and 'سند صرف للمورد' in voucher, 'recorded 60 SAR cash settlement with voucher')
post(path + '/pay', pay60, voucher)
deny(409, lambda: post(path + '/pay', dict(pay60, reference='DIFFERENT'), voucher), 'same request with changed payment reference denied')
rows = db(f'SELECT payment_id, historical_yer_amount, actual_yer_amount FROM T_purchase_supplier_payments WHERE invoice_id={iid} ORDER BY payment_id')
check([row[1:] for row in rows] == [['16520.0000','18000.0000'],['24780.0000','25200.0000']], 'two settlements capture exact historical and actual rates')
check('0.0000 SAR' in request(path), 'last payment closes original balance')
stale = post(f'cashups/save/{drawer}', close_before, voucher)
check(json.loads(stale).get('success') is False, 'native cash close rejects stale supplier movement revision', stale)
close_after = fdata(request(drawer_page), 'cashups_edit_form')
outflow = Decimal(close_before['closed_amount_cash'].replace(',','')) - Decimal(close_after['closed_amount_cash'].replace(',',''))
check(outflow == Decimal('25200') and close_after['supplier_revision'] == '1', 'native cash close subtracts one YER supplier settlement; bank excluded', outflow)
json_ok(post(f'cashups/save/{drawer}', close_after, voucher), 'fresh native cash close persists')
closed = db(f'SELECT closed_amount_cash FROM T_cash_up WHERE cashup_id={drawer}')
check(Decimal(closed[0][0]) == Decimal(close_after['closed_amount_cash'].replace(',','')), 'persisted drawer reconciles')
not_deleted = post('cashups/delete', {'ids[]':[drawer]}, voucher)
check(json.loads(not_deleted).get('success') is False and db(f'SELECT deleted FROM T_cash_up WHERE cashup_id={drawer}') == [['0']], 'drawer with posted history cannot be deleted')
payid = int(rows[-1][0])
page = request(path)
reverse = {'request_key': secrets.token_hex(24), 'payment_date': today, 'cash_up_id': drawer, 'reason': 'POS34 TEST REVERSAL'}
deny(409, lambda: post(f'{path}/reverse/{payid}', reverse, page), 'cash reversal cannot reopen closed drawer')
cashup['description'] = 'POS34 reversal drawer'
drawer2 = int(json_ok(post('cashups/save', cashup, request('cashups/view')), 'opened independent reversal drawer')['id'])
before_rev = fdata(request(f'cashups/view/{drawer2}'), 'cashups_edit_form')
page = request(path)
reverse['cash_up_id'] = drawer2
rv = post(f'{path}/reverse/{payid}', reverse, page)
check('قيد عكسي' in rv and 'POS34 TEST REVERSAL' in rv and today in rv, 'reversal voucher preserves original ID, reason and date')
post(f'{path}/reverse/{payid}', reverse, rv)
check('60.0000 SAR' in request(path) and db(f'SELECT COUNT(*) FROM T_purchase_supplier_payments WHERE reversal_of_id={payid}') == [['1']],
      'reversal reopens only its allocation and replay has no new effect')
after_rev = fdata(request(f'cashups/view/{drawer2}'), 'cashups_edit_form')
check(Decimal(after_rev['closed_amount_cash'].replace(',','')) - Decimal(before_rev['closed_amount_cash'].replace(',','')) == Decimal('25200'),
      'cash reversal restores exact tender in new drawer')

_, race = invoice_fixture('POS34-RACE', currency='YER', original='100', historical='100', rate='1')
page = request(race)
post(race + '/open', fdata(page, 'supplier-payment-form'), page)
sessions = [run_path(str(helper)), run_path(str(helper))]
for s in sessions:
    login(s)
def contender(s):
    html = s['request'](race)
    form = dict(s['fdata'](html, 'supplier-payment-form'), invoice_amount='60', payment_amount='60',
                payment_method='bank', payment_currency='YER', reference='RACE')
    try:
        return 'سند صرف للمورد' in s['post'](race + '/pay', form, html)
    except HTTPError as e:
        if e.code != 409:
            raise
        return False
with ThreadPoolExecutor(max_workers=2) as pool:
    check(sorted(pool.map(contender, sessions)) == [False, True], 'two web sessions cannot overallocate the same invoice')
check('40.0000 YER' in request(race), 'one concurrent payment was committed')

_, closed_path = invoice_fixture('POS34-LOCKED')
page = request(closed_path)
closed_form = fdata(page, 'supplier-payment-form')
db(f"UPDATE T_inventory_history_window SET closed_through='{today}' WHERE id=1")
deny(409, lambda: post(closed_path + '/open', closed_form, page), 'closed period blocks posting')
db("UPDATE T_inventory_history_window SET closed_through=NULL WHERE id=1")
_, draft = invoice_fixture('POS34-DRAFT', status='draft')
deny(409, lambda: post(draft + '/open', closed_form, page), 'draft invoices cannot create payables')
check(db('CHECKSUM TABLE ' + stock_tables) == before, 'settlement and reversal never duplicate stock, sales, customer payments or expenses')

db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS34','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos34restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS34' AND p.last_name='Restricted';"
   "INSERT INTO T_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group"
   " FROM T_grants g CROSS JOIN T_employees e WHERE g.person_id=1 AND e.username='pos34restricted'"
   " AND (g.permission_id IN ('receivings','receivings_stock'));")
clerk = run_path(str(helper))
clerk['post']('login', {'username':'pos34restricted','password':password}, clerk['request']('login'))
deny(403, lambda: clerk['request'](path), 'ordinary receiving clerk cannot read supplier ledger')
deny(403, lambda: clerk['post'](path + '/pay', pay60, clerk['request']('receivings')), 'ordinary receiving clerk cannot post supplier payment')

from playwright.sync_api import expect, sync_playwright
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                               args=['--no-proxy-server', '--disable-background-networking'])
    for width in (320, 390, 1280):
        with browser.new_context(viewport={'width': width, 'height': 820}, has_touch=width < 768,
                                 is_mobile=width < 768, service_workers='block') as ctx:
            ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
            tab = ctx.new_page()
            tab.goto(base + '/login')
            tab.locator('#input-username').fill(user)
            tab.locator('input[name=password]').fill(password)
            tab.locator('#submit-button').click()
            response = tab.goto(base + '/' + path)
            expect(tab.locator('#supplier-payment-form')).to_be_visible()
            expect(tab.locator('html')).to_have_attribute('dir', 'rtl')
            check(response.ok and tab.evaluate('document.documentElement.scrollWidth <= innerWidth'),
                  f'{width}px Arabic payment form and history fit viewport')
    browser.close()

# Actual browser entry for the new optional first-payment and conditional currency UX.
unpaid_id, unpaid_path = invoice_fixture('POS34-UX-UNPAID')
cash_id, cash_path = invoice_fixture('POS34-UX-CASH')
foreign_id, foreign_path = invoice_fixture('POS34-UX-FOREIGN')
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                               args=['--no-proxy-server', '--disable-background-networking'])
    tab = browser.new_page(viewport={'width': 390, 'height': 844})
    tab.goto(base + '/login')
    tab.locator('#input-username').fill(user)
    tab.locator('input[name=password]').fill(password)
    tab.locator('#submit-button').click()
    tab.wait_for_url('**/home')
    tab.goto(base + '/' + unpaid_path)
    expect(tab.locator('#supplier-invoice-amount')).to_be_hidden()
    expect(tab.locator('#supplier-payment-submit')).to_have_text('تسجيل فاتورة غير مدفوعة')
    tab.locator('#supplier-payment-submit').click()
    expect(tab.locator('[data-testid=supplier-balance]')).to_contain_text('100.0000 SAR')
    check(db(f'SELECT COUNT(*) FROM T_purchase_supplier_payments WHERE invoice_id={unpaid_id}') == [['0']],
          'unpaid browser route opens only terms')

    # A deliberately missing applied amount cannot open unpaid terms if first-payment intent is selected.
    tab.goto(base + '/' + cash_path)
    tab.locator('#supplier-first-payment summary').click()
    expect(tab.locator('#supplier-invoice-amount')).to_be_visible()
    expect(tab.locator('#supplier-foreign-field')).to_be_hidden()
    tab.locator('#supplier-invoice-amount').fill('20')
    tab.locator('#supplier-method').select_option('cash')
    expect(tab.locator('#supplier-currency')).to_have_value('YER')
    expect(tab.locator('#supplier-paid-field')).to_be_visible()
    tab.locator('#supplier-amount').fill('10000')
    tab.locator('#supplier-ref').fill('POS34-UX-CASH-20')
    if tab.locator('#supplier-drawer').count():
        tab.locator('#supplier-drawer').select_option(str(drawer2))
    drawer_before_ux = fdata(request(f'cashups/view/{drawer2}'), 'cashups_edit_form')
    tab.locator('#supplier-payment-submit').click()
    expect(tab).to_have_url(re.compile(r'/voucher/\d+$'))
    movements = db(f'SELECT invoice_amount,payment_currency,payment_amount,actual_yer_amount,cash_up_id FROM T_purchase_supplier_payments WHERE invoice_id={cash_id}')
    check(movements == [['20.0000', 'YER', '10000.0000', '10000.0000', str(drawer2)]],
          'actual browser 20 SAR reduces debt; only 10000 YER debited to open drawer')
    drawer_after_ux = fdata(request(f'cashups/view/{drawer2}'), 'cashups_edit_form')
    check(Decimal(drawer_before_ux['closed_amount_cash'].replace(',','')) -
          Decimal(drawer_after_ux['closed_amount_cash'].replace(',','')) == Decimal('10000'),
          'cash drawer closing calculation decreases by exactly 10000 YER')
    tab.reload()
    check(db(f'SELECT COUNT(*) FROM T_purchase_supplier_payments WHERE invoice_id={cash_id}') == [['1']],
          'voucher refresh creates no duplicate payment')
    tab.goto(base + '/' + cash_path)
    expect(tab.locator('[data-testid=supplier-balance]')).to_contain_text('80.0000 SAR')
    # Switch to paying in the invoice currency: derive matching actual amount; require explicit YER equivalent.
    tab.set_viewport_size({'width': 1280, 'height': 900})
    tab.goto(base + '/' + foreign_path)
    tab.locator('#supplier-first-payment summary').click()
    tab.locator('#supplier-pay-full').click()
    expect(tab.locator('#supplier-invoice-amount')).to_have_value('100.0000')
    tab.locator('#supplier-currency').select_option('SAR')
    expect(tab.locator('#supplier-paid-field')).to_be_hidden()
    expect(tab.locator('#supplier-amount')).to_have_value('100.0000')
    expect(tab.locator('#supplier-foreign-field')).to_be_visible()
    tab.locator('#supplier-yereq').fill('50000')
    tab.locator('#supplier-ref').fill('POS34-FULL-SAR')
    tab.screenshot(path='/tmp/pos93-supplier-foreign-1280.png')
    tab.locator('#supplier-payment-submit').click()
    expect(tab).to_have_url(re.compile(r'/voucher/\d+$'))
    check(db(f'SELECT invoice_amount,payment_currency,payment_amount,actual_yer_amount,cash_up_id FROM T_purchase_supplier_payments WHERE invoice_id={foreign_id}') ==
          [['100.0000','SAR','100.0000','50000.0000','NULL']],
          'same-currency full payment submits derived amount and entered YER equivalent exactly')
    tab.goto(base + '/' + foreign_path)
    expect(tab.locator('[data-testid=supplier-balance]')).to_contain_text('0.0000 SAR')

    # Overpayment keeps the operator's draft and no write.
    tab.goto(base + '/' + unpaid_path)
    tab.locator('#supplier-invoice-amount').fill('120')
    tab.locator('#supplier-amount').fill('60000')
    tab.locator('#supplier-ref').fill('POS34-OVERPAY-DRAFT')
    tab.locator('#supplier-payment-submit').click()
    expect(tab.locator('.alert-danger')).to_be_visible()
    expect(tab.locator('#supplier-invoice-amount')).to_have_value('120')
    expect(tab.locator('#supplier-amount')).to_have_value('60000')
    expect(tab.locator('#supplier-ref')).to_have_value('POS34-OVERPAY-DRAFT')
    check(db(f'SELECT COUNT(*) FROM T_purchase_supplier_payments WHERE invoice_id={unpaid_id}') == [['0']],
          'rejected browser overpayment preserves inputs and writes nothing')
    browser.close()
