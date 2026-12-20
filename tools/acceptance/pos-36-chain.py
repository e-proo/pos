#!/usr/bin/env python3
"""Actual POS-32 invoice -> POS-34 payouts -> POS-35 readback on disposable YER POS."""
import datetime as dt
import os
import re
import sys
import uuid
from decimal import Decimal
import json
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from zoneinfo import ZoneInfo

fx = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, request, post, check, json_ok = (
    fx[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'json_ok')
)
check(fx['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'}
      and bool(re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema))
      and db('SELECT DATABASE()') == [[schema]], 'POS-36 disposable isolated application and database')
ref = os.environ['POS36_INVOICE_REFERENCE']
assert re.fullmatch(r'[A-Za-z0-9-]{1,80}', ref), 'use a synthetic acceptance invoice reference'
row = db(f"""SELECT invoice_id, supplier_id, receiving_id, invoice_total, historical_yer_total
    FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'
    AND currency_code='SAR' AND status='posted'""")
check(len(row) == 1 and list(map(Decimal, row[0][3:])) == [100, 41300],
      'POS-36 input is one posted actual SAR invoice with locked 413 YER rate')
iid = int(row[0][0])
sid = int(row[0][1])
receiving_id = int(row[0][2])
auth = post('login', {'username': os.environ.get('POS_TEST_USERNAME', 'admin'),
                      'password': os.environ.get('POS_TEST_PASSWORD', 'pointofsale')}, request('login'))
check('login-form' not in auth, 'POS-36 authenticated test owner')
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date().isoformat()
endpoint = f'supplier-payables/invoice/{iid}'
ledger = lambda: db(f"""SELECT CAST(invoice_amount AS DECIMAL(19,4)), CAST(actual_yer_amount AS DECIMAL(19,4)),
    CAST(historical_yer_amount AS DECIMAL(19,4)), payment_method, cash_up_id
    FROM T_purchase_supplier_payments WHERE invoice_id={iid} ORDER BY payment_id""")
cash_balance = lambda d: Decimal(re.search(r'name="closed_amount_cash"[^>]*value="([^"]+)"',
                       request(f'cashups/view/{d}')).group(1).replace(',', ''))
untouched = 'CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_inventory,T_item_quantities,T_receivings'
anchor = db(untouched)

if '--read-only' not in sys.argv:
    check(ledger() == [], 'POS-36 no existing settlement on acceptance invoice')
    clock = dt.datetime.now(ZoneInfo('Asia/Aden'))
    time_format = '%Y-%m-%d %H:%M:%S'
    opened = max(clock - dt.timedelta(minutes=1), clock.replace(hour=0, minute=0, second=0))
    json_ok(post('cashups/save', {'open_date': opened.strftime(time_format),
          'close_date': opened.strftime(time_format), 'open_amount_cash': '50000', 'transfer_amount_cash': '0',
          'closed_amount_cash': '0', 'closed_amount_due': '0', 'closed_amount_card': '0',
          'closed_amount_check': '0', 'description': 'POS36 synthetic shift'}, request('cashups/view')),
          'POS-36 opened isolated drawer')
    drawer = int(db('SELECT MAX(cashup_id) FROM T_cash_up')[0][0])
    before = cash_balance(drawer)
    stale_close = fx["fdata"](request(f"cashups/view/{drawer}"), "cashups_edit_form")
    check(f'{iid}' in request(endpoint), 'POS-36 real payable review screen')
    post(endpoint + '/open', {'request_key': uuid.uuid4().hex, 'due_date': today}, request(endpoint))
    first = {'request_key': uuid.uuid4().hex, 'payment_date': today, 'invoice_amount': '40',
             'payment_currency': 'YER', 'payment_amount': '18000', 'payment_method': 'cash',
             'cash_up_id': str(drawer), 'reference': 'POS36-CASH-40'}
    post(endpoint + '/pay', first, request(endpoint))
    check(len(ledger()) == 1 and cash_balance(drawer) == before - 18000,
          'POS-36 40 SAR settled for 18,000 YER; the drawer reflects it once')
    post(endpoint + '/pay', first, request(endpoint))
    check(len(ledger()) == 1 and cash_balance(drawer) == before - 18000,
          'POS-36 same payment request never duplicates the payout')
    second = dict(first, request_key=uuid.uuid4().hex, invoice_amount='60', payment_amount='25200',
                  payment_method='bank', cash_up_id='', reference='POS36-BANK-60')
    post(endpoint + '/pay', second, request(endpoint))
    check(cash_balance(drawer) == before - 18000, 'POS-36 bank payout does not touch cash')
    try:
        post(f'receivings/delete/{receiving_id}', {'reason':'POS36 attempt to void settled receiving'}, request('receivings'))
    except HTTPError as e:
        check(e.code == 409, 'POS-36 allocated supplier payments prevent invoice/stock reversal')
    else:
        raise AssertionError('stock reversal of a settled supplier invoice unexpectedly allowed')

    drawer_page = request(f'cashups/view/{drawer}')
    stale = json.loads(post(f'cashups/save/{drawer}', stale_close, drawer_page))
    check(stale.get('success') is False, 'POS-36 outdated close cannot ignore committed supplier cash')
    fresh_close = fx['fdata'](request(f'cashups/view/{drawer}'), 'cashups_edit_form')
    # An opening and a first close in the same second are indistinguishable to the legacy drawer.
    if fresh_close['close_date'] == fresh_close['open_date']:
        import time
        time.sleep(1.1)
        fresh_close = fx['fdata'](request(f'cashups/view/{drawer}'), 'cashups_edit_form')
    json_ok(post(f'cashups/save/{drawer}', fresh_close, drawer_page), 'POS-36 saved current reconciled drawer close')
    check(cash_balance(drawer) == before - 18000, 'POS-36 stored closure reflects the actual supplier cash exactly once')
    try:
        post(endpoint + '/pay', dict(second, request_key=uuid.uuid4().hex, invoice_amount='1',
             payment_amount='420', reference='POS36-OVER'), request(endpoint))
    except HTTPError as e:
        check(e.code in (409, 422), 'POS-36 settled invoice rejects overpayment')
    else:
        raise AssertionError('expected overpayment denial')

entries = ledger()
check(len(entries) == 2 and [tuple(map(Decimal, x[:3])) for x in entries] ==
      [(40, 18000, 16520), (60, 25200, 24780)], 'POS-36 original, paid and historical currency amounts match')
check(sum(Decimal(x[0]) for x in entries) == 100 and
      sum(Decimal(x[1]) - Decimal(x[2]) for x in entries) == 1900,
      'POS-36 balance 0 SAR and realized loss 1,900 YER; original cost 41,300 YER')
check(entries[0][3] == 'cash' and entries[0][4].isdigit()
      and entries[1][3:] == ['bank', 'NULL'], 'POS-36 drawer belongs to cash payment only')
check(db(untouched) == anchor, 'POS-36 supplier settlement and readback never rewrite sales nor stock')
from urllib.parse import urlencode
from io import StringIO
import csv

params = urlencode({'from': today, 'through': today, 'supplier_id': sid, 'currency': 'SAR'})
screen = {section: request('purchase-supplier-reports?' + params + '&tab=' + section)
          for section in ('balances', 'activity', 'drawer')}
printable = request('purchase-supplier-reports/print?' + params)
exported = request('purchase-supplier-reports/export?' + params)
for label in ('screen', 'print'):
    def rows_in(section):
        html = screen[section] if label == 'screen' else printable
        section_html = re.search(rf'data-report-section="{section}"[^>]*>(.*?)</section>', html, re.S)[1]
        return [dict(re.findall(r'data-amount="([^"]+)"[^>]*>([^<]+)</bdi>', row))
                for row in re.findall(r'<tr\b[^>]*>(.*?)</tr>', section_html, re.S) if 'data-amount' in row]
    totals = rows_in('balances')
    activity = rows_in('activity')
    drawer = rows_in('drawer')
    check(len(totals) == 1 and totals[0]['currency'] == 'SAR'
          and Decimal(totals[0]['closing']) == 0 and Decimal(totals[0]['realized']) == 1900
          and Decimal(totals[0]['payments_yer']) == 43200 and
          [Decimal(row['realized']) for row in activity if row.get('reference') == ref and row['realized'] != '—']
          == [1480, 420] and len(drawer) == 1 and Decimal(drawer[0]['net']) == 18000,
          f'POS-36 {label}: 0 SAR, 1,900 YER realized and exactly 18,000 YER from drawer')
rows = list(csv.reader(StringIO(exported.lstrip('\ufeff'))))
check(any(ref in field for row in rows for field in row), 'POS-36 CSV has the traceable source reference')
check(db(untouched) == anchor, 'POS-36 printing and export are read-only')

if '--browser' in sys.argv:
    from playwright.sync_api import expect, sync_playwright
    with sync_playwright() as p:
        browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                                   args=['--no-proxy-server', '--disable-background-networking'])
        for width in [320, 390, 768, 1280]:
            with browser.new_context(viewport={'width': width, 'height': 900}, has_touch=width < 768,
                                     is_mobile=width < 768, service_workers='block') as ctx:
                ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
                page = ctx.new_page()
                page.goto(base + '/login')
                page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME', 'admin'))
                page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD', 'pointofsale'))
                page.locator('#submit-button').click()
                for path in [endpoint, 'purchase-supplier-reports?' + params]:
                    response = page.goto(base + '/' + path, wait_until='load')
                    expect(page.locator('html')).to_have_attribute('dir', 'rtl')
                    check(bool(response and response.ok) and page.evaluate('document.documentElement.scrollWidth <= innerWidth'),
                          f'POS-36 Arabic local-only {path.split("?")[0]} fits {width}px')
                if width == 1280:
                    pdf = page.goto(base + '/purchase-supplier-reports/print?' + params)
                    check(bool(pdf and pdf.ok) and len(page.pdf(format='A4')) > 1000,
                          'POS-36 generated actual A4 PDF from printable statement')
        browser.close()
