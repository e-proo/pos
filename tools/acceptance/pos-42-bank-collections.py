#!/usr/bin/env python3
"""POS-42 bank collection acceptance on the disposable cash shift fixture only."""
import datetime as dt
import json
import re
import subprocess
import time
import uuid
from concurrent.futures import ThreadPoolExecutor
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from zoneinfo import ZoneInfo

fixture = run_path(str(Path(__file__).with_name('pos-cash-shifts.py')))
h = fixture['h']
act, switch, total, scalar, forbidden = (
    fixture[k] for k in ('act', 'switch', 'total', 'scalar', 'forbidden')
)
customer, drawer, old_id, shift_a, shift_b = (
    fixture[k] for k in ('customer', 'drawer_a', 'old_id', 'shift_a', 'shift_b')
)
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date()
yesterday = today - dt.timedelta(days=1)
invoice_path = f'collections/collect/{old_id}'
# Move the synthetic invoice date only, before the bank receipt exists.
h.db(f"UPDATE T_sales SET sale_time='{yesterday} 10:00:00' WHERE sale_id={old_id}")
prior = lambda: h.db(f'SELECT expected_cash,expected_bank FROM T_pos_cash_shifts WHERE id IN ({shift_a},{shift_b}) ORDER BY id')
closed_totals = prior()
payment_report = lambda day: re.sub(r'\\u([0-9a-f]{4})', lambda m: chr(int(m[1], 16)),
                                    h.request(f'reports/summary_payments/{day}/{day}'), flags=re.I)
before_original_report = payment_report(yesterday)
opening_page = h.request('opening-balances')
preview = h.post('opening-balances/preview', {'customer_id':customer, 'source_ref':'BANK-OPEN-FIXTURE',
                 'amount':'20000', 'due_date':'', 'effective_date':str(yesterday)}, opening_page)
opening_key = re.search(r'name="key" value="([^"]+)"', preview).group(1)
h.post('opening-balances/approve', {'key':opening_key, 'confirmed':'yes'}, preview)
opening_id = int(scalar("SELECT opening_id FROM T_customer_opening_balances WHERE source_ref='BANK-OPEN-FIXTURE'"))
opening_path = f'collections/opening/{opening_id}'

def new_form(path, amount, reference):
    page = h.request(path)
    form = h.fdata(page, 'customer-collection-form')
    form.update(channel='bank', reference_code=reference, confirmed_received='1', amount=amount)
    return page, form

def payments_setting(on):
    h.post('office/payment-methods', {'bank':str(int(on)), 'check':'1'}, h.request('office/payment-methods'))

before = lambda: h.db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_collection_receipts,T_inventory,T_pos_cash_movements')
baseline = before()
page, form = new_form(invoice_path, '55', 'TEST-BANK-<A>')
h.check('id="collection-channel"' not in page, 'disabled bank removed from collection form')
h.check(forbidden(lambda: h.post(invoice_path, form), 409), 'server rejects a new disabled-bank receipt')
payments_setting(True)
page, form = new_form(invoice_path, '55', 'TEST-BANK-<A>')
h.check('id="collection-channel"' in page and 'value="bank"' in page and 'value="cash"' in page,
        'enabled bank is offered without removing cash')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, confirmed_received='')), 400), 'bank requires confirmation of funds')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, reference_code='  ')), 400), 'bank requires a nonempty reference')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, reference_code='X'*41)), 400), 'reference length enforced server-side')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, channel='check')), 400), 'collection methods are allowlisted')
h.check(forbidden(lambda: h.post(invoice_path, form), 409), 'active shifts require the assigned/default drawer to be open')
h.check(before() == baseline, 'rejected requests did not write a receipt, sale, stock, or shift movement')

act('open', {'drawer_id':drawer,'opening_cash':'10000'})
shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
sales_stock = h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities')
page, opening_form = new_form(opening_path, '5000', 'TEST-WALLET-01')
opening_receipt = h.post(opening_path, opening_form, page)
h.check('TEST-WALLET-01' in opening_receipt and '15000.00' in opening_receipt
        and 'محافظ وبنوك' in opening_receipt, 'bank receipt for opening debt includes reference and amount left')
h.check(h.db(f"SELECT sale_id,payment_id,channel,amount,balance_after FROM T_customer_collection_receipts WHERE opening_id={opening_id}") ==
        [['NULL','NULL','bank','5000.00','15000.00']], 'opening receipt creates no synthetic sale/payment')
receipt = h.post(invoice_path, form)
h.check('TEST-BANK-&lt;A&gt;' in receipt and '45.00' in receipt, 'linked receipt shows escaped reference and remaining debt')
h.check(h.db(f"SELECT c.channel,c.amount,c.balance_after,c.reference_code,p.reference_code,DATE(c.received_at),DATE(p.payment_time) "
             f"FROM T_customer_collection_receipts c JOIN T_sales_payments p USING(payment_id) WHERE c.request_key='{form['request_key']}'") ==
        [['bank','55.00','45.00','TEST-BANK-<A>','TEST-BANK-<A>',str(today),str(today)]],
        'native invoice payment and receipt match exactly on collection date')
h.check(total(shift,'cash') == 0 and total(shift,'bank') == Decimal(5055)
        and prior() == closed_totals, 'only the collecting shift bank total changes; closed shifts and cash stay unchanged')
h.check(h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities') == sales_stock, 'collections never create sales or move stock')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, reference_code='CHANGED')), 409), 'same request key cannot change reference')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, channel='cash', reference_code='')), 409), 'same request key cannot change channel')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, request_key=str(uuid.uuid4()), amount='45.01')), 409), 'bank payment cannot exceed remaining debt')
payments_setting(False)
h.check('TEST-BANK-&lt;A&gt;' in h.post(invoice_path, form)
        and 'TEST-WALLET-01' in h.post(opening_path, opening_form)
        and total(shift,'bank') == Decimal(5055), 'replay after disabling bank returns existing receipts without duplicating ledger')
h.check(forbidden(lambda: h.post(invoice_path, dict(form, request_key=str(uuid.uuid4()), amount='10')), 409), 'disabled bank still rejects new receipts')
rows = lambda html: re.search(r'^\s*data: (\[.*\]),\s*$', html, re.M)
today_report = payment_report(today)
h.check('تحصيل أرصدة افتتاحية عبر المحافظ والبنوك' in today_report and ('5,000' in today_report)
        and 'محافظ وبنوك' in today_report and '255' in today_report,
        'payment report includes bank opening collection under its own channel')
bank_row = next(row for row in json.loads(rows(today_report).group(1)) if row['trans_type'] == 'محافظ وبنوك')
h.check(int(bank_row['trans_sales']) == 1, 'the bank receipt is a payment, not another sale in the summary')
after_original_report = payment_report(yesterday)
# Compare report financial rows, ignoring CSRF tokens or server clock changes in the page.
orig, after = rows(before_original_report), rows(after_original_report)
h.check(orig is not None and after is not None and orig.group(1) == after.group(1),
        'later bank collection does not rewrite the original sale-day payment report')
version = scalar(f'SELECT version FROM T_pos_cash_shifts WHERE id={shift}')
act('close', {'shift_id':shift,'counted_cash':'10000','counted_bank':'5055','version':version})
h.check([Decimal(v) for v in h.db(f'SELECT expected_cash,expected_bank FROM T_pos_cash_shifts WHERE id={shift}')[0]] == [10000,5055],
        'receipt bank total reconciles at shift close, independently of cash')
switch('cashier_a')
h.check(forbidden(lambda: h.request(invoice_path), 403), 'cashier without sales-report grant cannot open collection')
h.check(forbidden(lambda: h.post(invoice_path, form, h.request('sales')), 403), 'cashier without sales-report grant cannot submit collection')
# Hold the debt row until both independently authenticated HTTP requests are
# waiting in InnoDB. A single-worker server cannot falsely pass this assertion.
switch('admin')
payments_setting(True)
act('open', {'drawer_id':drawer, 'opening_cash':'0'})
race_shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
sessions = [run_path(str(Path(__file__).with_name('pos-phase1.py'))) for _ in range(2)]
for session in sessions:
    auth = session['post']('login', {'username':'admin','password':'pointofsale'}, session['request']('login'))
    h.check('id="login-form"' not in auth, 'authenticated separate collection session')
forms = [{**session['fdata'](session['request'](opening_path), 'customer-collection-form'),
          'channel':'bank', 'amount':'9000', 'reference_code':f'RACE-WALLET-{i}', 'confirmed_received':'1'}
         for i, session in enumerate(sessions)]

def submit(index):
    try:
        response = sessions[index]['post'](opening_path, forms[index])
        return 200 if 'pos-credit-receipt' in response else 0
    except HTTPError as error:
        return error.code

with subprocess.Popen([h.db_cli, '-N', '-B', '--unbuffered'], stdin=subprocess.PIPE,
                      stdout=subprocess.PIPE, text=True) as lock:
    lock.stdin.write(f'START TRANSACTION; SELECT opening_id FROM {h.prefix}customer_opening_balances '
                     f'WHERE opening_id={opening_id} FOR UPDATE;\n')
    lock.stdin.flush()
    h.check(lock.stdout.readline().strip() == str(opening_id), 'test holds only the synthetic debt row')
    with ThreadPoolExecutor(max_workers=2) as clients:
        pending = [clients.submit(submit, i) for i in range(2)]
        deadline = time.monotonic() + 8
        waits = 0
        try:
            while time.monotonic() < deadline:
                waits = int(scalar("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state='LOCK WAIT' "
                                   "AND trx_query LIKE '%customer_opening_balances%FOR UPDATE%'"))
                if waits >= 2:
                    break
                time.sleep(0.15)
        finally:
            lock.stdin.write('COMMIT;\n')
            lock.stdin.flush()
            lock.stdin.close()
        results = sorted(future.result(timeout=30) for future in pending)
        h.check(waits >= 2 and results == [200,409], 'two simultaneous collections serialize; only one is accepted',
                (waits,results))

h.check(total(race_shift,'cash') == 0 and total(race_shift,'bank') == Decimal(9000)
        and h.db(f"SELECT COUNT(*),SUM(amount),MIN(balance_after) FROM T_customer_collection_receipts WHERE opening_id={opening_id}") ==
        [['2','14000.00','6000.00']], 'racing bank collections write only one receipt and movement')
print('POS-42 bank collection acceptance complete.')
