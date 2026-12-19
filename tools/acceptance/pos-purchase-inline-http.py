#!/usr/bin/env python3
"""Verify inline invoice side effects against a loopback, seeded disposable database."""
from decimal import Decimal
from html import unescape
from pathlib import Path
from re import search
from runpy import run_path
from urllib.error import HTTPError
from uuid import uuid4
import datetime

fixture = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, get, post, check, json = (fixture[k] for k in ('db', 'request', 'post', 'check', 'json'))
from os import environ
assert environ.get('POS_RECEIVING_DISPOSABLE') == 'ospos_demo'
assert db('SELECT DATABASE()') == [['ospos_demo']]
post('login', {'username': environ['POS_TEST_USERNAME'], 'password': environ['POS_TEST_PASSWORD']}, get('login'))
supplier = db("SELECT person_id FROM T_suppliers WHERE company_name LIKE '%الألبان%' LIMIT 1")[0][0]
other = db("SELECT person_id FROM T_suppliers WHERE company_name LIKE '%المحلي%' LIMIT 1")[0][0]
a, b = '2000000000015', '2000000000022'
ids = db(f"SELECT item_id FROM T_items WHERE item_number IN ('{a}', '{b}') ORDER BY item_number")
def catalog():
    return db(f"SELECT cost_price,unit_price FROM T_items WHERE item_id IN ({ids[0][0]}, {ids[1][0]}) ORDER BY item_id")

page = post('receivings/selectSupplier', {'supplier': supplier}, get('receivings'))
page = post('receivings/add', {'item': a}, page)
page = post('receivings/add', {'item': b}, page)
key = search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
lines = [search(r'data-pos-invoice-line="(\d+):' + item[0] + r':', page)[1] for item in ids]
ref = 'INLINE-HTTP-' + uuid4().hex[:10]
data = {'purchase_inline': '1', 'receiving_request_key': key, 'purchase_currency': 'SAR',
        'purchase_invoice_date': str(datetime.date.today()), 'purchase_invoice_reference': ref}

def add_line(payload, line, price):
    return payload | {f'purchase_unit_price[{line}]': price, f'purchase_discount[{line}]': '0',
                      f'purchase_discount_type[{line}]': 'fixed', f'purchase_charges[{line}]': '0'}

first = add_line(data, lines[0], '٠٫٧٠')
preview = json.loads(post('receivings/purchasePreview', first | {'purchase_partial': '1'}, page))
check(preview['fingerprint'] == '' and len(preview['lines']) == 1, 'first line preview without approval fingerprint')
check(Decimal(preview['lines'][0]['new']) == Decimal(preview['rate']) * Decimal('0.70'), 'server conversion from Arabic digits')
full = add_line(first, lines[1], '1.2')
preview = json.loads(post('receivings/purchasePreview', full, page))
check(len(preview['fingerprint']) == 64 and len(preview['lines']) == 2, 'two rows produce a complete fingerprint')
base = catalog()
costs = {str(line['line']): line['new'] for line in preview['lines']}
payload = full | {'purchase_preview_fingerprint': preview['fingerprint']}
choice = f'purchase_reference_cost[{lines[0]}]'
try:
    post('receivings/complete', payload | {choice: '1'}, page)
except HTTPError as exc:
    check(exc.code == 409 and catalog() == base, 'incorrect reference cost rejected without writing')
else:
    raise AssertionError('changed cost allowed')

receipt = post('receivings/complete', payload | {choice: costs[lines[0]]}, page)
check('purchase-invoice-snapshot' in receipt and ref in receipt, 'posted two-line foreign purchase')
after = catalog()
check(Decimal(after[0][0]) == Decimal(costs[lines[0]]) and after[1][0] == base[1][0],
      'explicit cost updated first item; unselected cost stays the same')
check([row[1] for row in after] == [row[1] for row in base], 'both selling prices stay unchanged')
invoice = db(f"SELECT invoice_id,receiving_id FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'")
assert len(invoice) == 1
check(db(f"SELECT COUNT(*) FROM T_purchase_currency_invoice_lines WHERE invoice_id={invoice[0][0]}") == [['2']],
      'one invoice with two immutable source lines')
movements = db(f"SELECT COUNT(*) FROM T_inventory WHERE trans_comment='RECV {invoice[0][1]}'")
post('receivings/complete', payload | {choice: costs[lines[0]]}, page)
check(movements == [['2']] and db(f"SELECT COUNT(*) FROM T_inventory WHERE trans_comment='RECV {invoice[0][1]}'") == movements,
      'retry does not duplicate stock movements')
page = post('receivings/selectSupplier', {'supplier': supplier}, get('receivings'))
page = post('receivings/add', {'item': a}, page)
pattern = r'data-purchase-defaults="([^"]+)"'
prior = json.loads(unescape(search(pattern, page)[1]))
check(prior['SAR']['1'] == '0.7', 'same supplier and pack returns latest original price')
page = post('receivings/selectSupplier', {'supplier': other}, page)
prior = json.loads(unescape(search(pattern, page)[1]))
check(not prior or not any('0.7' in quotes.values() for quotes in prior.values()), 'supplier change does not reuse unrelated price')
