#!/usr/bin/env python3
"""Unified POS-42 acceptance through HTTP and read-only DB checks on a fresh fixture."""
import csv
import datetime as dt
import json
import re
from collections import Counter
from decimal import Decimal
from io import StringIO
from pathlib import Path
from runpy import run_path
from urllib.parse import urlencode
from zoneinfo import ZoneInfo

# This suite asserts empty, disposable, loopback DB before writing any fixtures.
fixture = run_path(str(Path(__file__).with_name('pos-cash-shifts.py')))
h, act, scalar, total, forbidden = (fixture[k] for k in ('h', 'act', 'scalar', 'total', 'forbidden'))
drawer = fixture['drawer_a']
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date()
yesterday = today - dt.timedelta(days=1)
label = 'POS42Reconciliation'
sku = '2000000000039'
D = Decimal


def payment_rows(day):
    report = h.request(f'reports/summary_payments/{day}/{day}')
    return {line['trans_type']: line for line in json.loads(re.search(r'^\s*data: (\[.*\]),\s*$', report, re.M)[1])}


payments_before = payment_rows(today)
prior_payments_before = payment_rows(yesterday)
customer_fields = dict.fromkeys(('discount', 'package_id', 'email', 'phone_number', 'address_1',
                                'address_2', 'city', 'state', 'zip', 'country', 'comments',
                                'tax_id', 'account_number', 'company_name', 'sales_tax_code_id'), '')
customer_fields.update(first_name=label, last_name='Fixture', date=f'{today} 09:00:00', employee_id=1)
cid = int(h.json_ok(h.post('customers/save', customer_fields, h.request('customers')),
                    'POS-42 isolated customer')['id'])
def verify_directory_balance(expected, display=None):
    display = expected if display is None else display
    result = json.loads(h.request('customers/search?' + urlencode({
        'search': label, 'limit': 25, 'offset': 0, 'sort': 'people.person_id', 'order': 'asc',
    })))
    row = json.loads(h.request(f'customers/row/{cid}'))
    stmt = json.loads(h.request(f'customers/statement/{cid}?format=json'))
    h.check(len(result['rows']) == 1 and h.money(result['rows'][0]['total']) == display
            and h.money(row['total']) == display and D(stmt['outstanding']) == expected,
            f'customer directory, row and statement agree: {expected} YER', result['rows'][0].get('total'))


h.check(json.dumps('المتبقي عليه', ensure_ascii=True)[1:-1] in h.request('customers'), 'customer directory labels the amount as outstanding')
verify_directory_balance(0)
loc = int(fixture['loc'])
h.json_ok(h.post('items/save', {'name': label, 'category':'Fixture', 'item_number':sku, 'description':'',
                              'tax_names[]':[''], 'tax_percents[]':[''], 'receiving_quantity':1, 'qty_per_pack':1,
                              'unit_price':5000, 'cost_price':3000, 'reorder_level':0, 'pack_name':'piece',
                              f'quantity_{loc}':25}, h.request('items')), 'POS-42 isolated 5,000 YER item')
open_page = h.request('opening-balances')
preview = h.post('opening-balances/preview', {'customer_id':cid, 'source_ref':'POS42-OPEN', 'amount':'20000',
                 'due_date':'', 'effective_date':str(yesterday)}, open_page)
key = re.search(r'name="key" value="([^"]+)"', preview)[1]
h.post('opening-balances/approve', {'key':key, 'confirmed':'yes'}, preview)
opening = int(scalar(f'SELECT opening_id FROM T_customer_opening_balances WHERE customer_id={cid}'))
verify_directory_balance(20000)
h.post('office/payment-methods', {'bank':'1','check':'1'}, h.request('office/payment-methods'))
act('open', {'drawer_id':drawer,'opening_cash':'10000'})
shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))

def checkout(qty, tender, due):
    page = h.post('sales/selectCustomer', {'customer':cid}, h.request('sales'))
    for _ in range(qty):
        page = h.post('sales/add', {'item':sku}, page)
    form = h.fdata(page, 'buttons_form')
    form.update(checkout_amount=tender, checkout_method='cash', checkout_intent='credit',
                receivable_due_date=str(due))
    result = h.post('sales/complete', form, page)
    h.check('receipt_wrapper_58' in result, f'POS-42 credit checkout ({qty} units, {tender} tender)')
    return int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}')), form

full, _ = checkout(6, '0', today)
mixed, sale_request = checkout(4, '5000', today + dt.timedelta(days=7))
verify_directory_balance(65000)
h.check(full != mixed and h.db(f'SELECT sale_id,original_due FROM T_customer_receivables WHERE customer_id={cid} ORDER BY sale_id')
        == [[str(full),'30000.00'],[str(mixed),'15000.00']], 'POS-42 gross 30,000 credit + 20,000 mixed creates 45,000 new debt')
h.check(h.paid(full) == 0 and h.paid(mixed) == 5000 and h.stock()[sku] == 15,
        'POS-42 mixed received 5,000; exactly 10 units left inventory')

def collect(path, amount, channel, reference=''):
    page = h.request(path)
    form = h.fdata(page, 'customer-collection-form')
    form.update(amount=str(amount), channel=channel)
    if channel == 'bank':
        form.update(reference_code=reference, confirmed_received='1')
    return h.post(path, form, page), form

def return_one(sale, qty='-1'):
    page = h.post('sales/changeMode', {'mode':'return'}, h.request('sales'))
    page = h.post('sales/add', {'item':f'POS {sale}'}, page)
    line = re.search(r'id="cart_(\d+)"', page)[1]
    fields = h.fdata(page, f'cart_{line}')
    fields.update(quantity=qty, discount_type=0, discounted_total='')
    page = h.post(f'sales/editItem/{line}', fields, page)
    settlement = h.fdata(page, 'buttons_form')
    if 'id="return-channel"' in page:
        settlement.update(return_channel='cash', return_confirmed='1', return_reference='')
    return h.post('sales/complete', settlement, page)

# A debt-only return is supported before any collection on the original sale.
return_one(full)
ret = int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}'))
h.check(ret not in (full,mixed) and h.db(f'SELECT original_sale_id,kind,amount FROM T_pos_linked_returns WHERE return_sale_id={ret}')
        == [[str(full),'debt_credit','5000.00']] and h.paid(ret) == 0 and h.stock()[sku] == 16,
        'POS-42 linked return credits 5,000 debt and restores one unit without a cash refund')

verify_directory_balance(60000)
cash_path = f'collections/collect/{full}'
before_receipt = h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities')
cash_receipt, cash_form = collect(cash_path, 10000, 'cash')
h.check(all(x in cash_receipt for x in ('25000.00','10000.00','15000.00')) and
        h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities') == before_receipt,
        'POS-42 cash receipt 25,000 → 15,000; no new sale or stock movement')

verify_directory_balance(50000)
bank_path = f'collections/opening/{opening}'
before_receipt = h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities')
bank_receipt, bank_form = collect(bank_path, 5000, 'bank', 'POS42-WALLET-5000')
h.check('POS42-WALLET-5000' in bank_receipt and all(x in bank_receipt for x in ('20000.00','5000.00','15000.00'))
        and h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities') == before_receipt,
        'POS-42 bank receipt 20,000 → 15,000; no new sale or stock movement')

verify_directory_balance(45000)
receipt_rows = h.db(f'SELECT channel,amount,DATE(received_at),sale_id,opening_id FROM T_customer_collection_receipts WHERE sale_id IN ({full},{mixed}) OR opening_id={opening} ORDER BY receipt_id')
h.check(receipt_rows == [['cash','10000.00',str(today),str(full),'NULL'],
                         ['bank','5000.00',str(today),'NULL',str(opening)]],
        'POS-42 exactly two receipts attached to the correct debt on the receipt date')
h.check(int(scalar(f'SELECT COUNT(*) FROM T_sales WHERE customer_id={cid}')) == 3,
        'POS-42 exactly two sales and one return; collections are not sales')
movements = h.db(f'SELECT kind,channel,amount FROM T_pos_cash_movements WHERE shift_id={shift}')
h.check(Counter((a,b,D(c)) for a,b,c in movements) == Counter([
        ('sale','debt',D(30000)), ('sale','debt',D(15000)), ('sale','cash',D(5000)),
        ('collection','cash',D(10000)), ('return','debt',D(-5000)), ('collection','bank',D(5000))]),
        'POS-42 shift ledger has the six expected movements and no others', movements)
h.check(total(shift,'cash') == 15000 and total(shift,'bank') == 5000 and total(shift,'check') == 0,
        'POS-42 cash increase 15,000, bank 5,000 separate, no check movement')

aging = json.loads(h.request('customers/receivables?' + urlencode({'format':'json','q':label})))
fields = ('outstanding','overdue','today','future','undated')
h.check(len(aging['rows']) == 1 and [D(aging['rows'][0][k]) for k in fields] == [45000,0,15000,15000,15000],
        'POS-42 debt 45,000; due today 15,000, future 15,000, undated 15,000, overdue zero')
period = f'customers/statementPrint/{cid}?from={today}&to={today}'
statement = h.request(period)
csv_rows = list(csv.reader(StringIO(h.request(period+'&format=csv').lstrip('\ufeff'))))
h.check([D(row[1]) for row in csv_rows[2:8]] == [20000,45000,0,15000,5000,45000],
        'POS-42 statement independently matches opening, new debt, 15,000 collections, 5,000 return, closing')
running = D(20000)
for row in csv_rows[9:]:
    running += D(row[4])
    h.check(row[0].startswith(str(today)) and running == D(row[5]), 'POS-42 date and running balance for '+row[3])
h.check(Counter(D(row[4]) for row in csv_rows[9:]) == Counter([D(30000),D(15000),D(-10000),D(-5000),D(-5000)])
        and len(re.findall(r'<tr role="row" data-kind=', statement)) == 5
        and h.money(re.search(r'id="closing-balance"><bdi>(.*?)</bdi>', statement)[1]) == 45000
        and running == 45000, 'POS-42 printed statement and CSV reconcile line by line')
prior = list(csv.reader(StringIO(h.request(f'customers/statementPrint/{cid}?from={yesterday}&to={yesterday}&format=csv').lstrip('\ufeff'))))
h.check([D(row[1]) for row in prior[2:8]] == [0,0,20000,0,0,20000] and len(prior[9:]) == 1,
        'POS-42 previous day unchanged: only 20,000 opening, with no later receipts or returns')

sales = {int(row['sale_id']): row for row in h.report(str(today),str(today))['rows'] if str(row['sale_id']).isdigit()}
keys = ('amount_due','paid_amount','remaining_amount')
h.check([[h.money(sales[i][k]) for k in keys] for i in (full,mixed,ret)] ==
        [[30000,10000,15000],[20000,5000,15000],[-5000,0,0]],
        'POS-42 daily sales displays cumulative paid and exact remaining balances', {i:[sales[i][k] for k in keys] for i in (full,mixed,ret)})
payments_after = payment_rows(today)
cash_name = next(k for k in payments_before if k.startswith('نقد'))
bank_name = 'محافظ وبنوك'
opening_bank_name = 'تحصيل أرصدة افتتاحية عبر المحافظ والبنوك'
h.check(h.money(payments_after[cash_name]['trans_amount']) - h.money(payments_before[cash_name]['trans_amount']) == 15000
        and int(payments_after[cash_name]['trans_sales']) - int(payments_before[cash_name]['trans_sales']) == 1
        and payments_after[bank_name] == payments_before[bank_name]
        and h.money(payments_after[opening_bank_name]['trans_amount']) == 5000
        and int(payments_after[opening_bank_name]['trans_sales']) == 0
        and payment_rows(yesterday) == prior_payments_before,
        'POS-42 payment report: cash +15,000 from one cash-tender sale and a collection; opening bank 5,000 with zero sales')

checksums = lambda: h.db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_return_credits,'
                         'T_customer_collection_receipts,T_pos_linked_returns,T_pos_cash_movements,T_inventory,T_item_quantities')
before = checksums()
h.post('sales/complete', sale_request)
h.post(cash_path, cash_form)
h.post(bank_path, bank_form)
h.check(checksums() == before, 'POS-42 retries of mixed sale and both receipts do not duplicate financial or stock entries')
h.check(forbidden(lambda: h.post(cash_path, dict(cash_form, request_key='a3c45dae-5547-4ed1-b401-52d136e02772', amount='15000.01')), 409)
        and checksums() == before, 'POS-42 rejects overpayment without any partial write')

# A valid post-collection return is supported by the exception suite.
# Preserve this fixture's values while exercising the original quantity cap.
before = checksums()
return_one(full, '-7')
h.check(checksums() == before and h.stock()[sku] == 16,
        'POS-42 refuses a return above the original quantity, with no partial write')
h.post('sales/cancel', {}, h.request('sales'))

version = int(scalar(f'SELECT version FROM T_pos_cash_shifts WHERE id={shift}'))
act('close', {'shift_id':shift, 'version':version, 'counted_cash':'25000','counted_bank':'5000','counted_check':'0'})
snapshot = h.db(f'SELECT expected_cash,counted_cash,expected_bank,counted_bank,closed_at IS NOT NULL '
                f'FROM T_pos_cash_shifts WHERE id={shift}')[0]
h.check([D(val) for val in snapshot] == [25000,25000,5000,5000,1],
        'POS-42 actual closed shift reconciles 25,000 cash incl. float and separate 5,000 bank')
print('POS-42 unified reconciliation finished successfully.', flush=True)
