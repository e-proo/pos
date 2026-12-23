#!/usr/bin/env python3
"""Historical receipts preserve an in-progress sale on the isolated Phase 2 fixture."""
import re
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, request, post, check, Form = (h[k] for k in ('db', 'request', 'post', 'check', 'Form'))
check(h['urlsplit'](h['base']).scheme == 'http' and h['urlsplit'](h['base']).hostname in ('127.0.0.1', 'localhost')
      and re.fullmatch(r'pos44_[a-z0-9_]+_test', h['schema'])
      and db('SELECT DATABASE()') == [[h['schema']]], 'isolated reprint acceptance schema')
check(db('SELECT COUNT(*) FROM T_sales') == [['5']], 'existing five-sale fixture')
person = int(db('SELECT customer_id FROM T_sales WHERE sale_id=1')[0][0])
post('login', {'username': 'admin', 'password': 'pointofsale'}, request('login'))
page = post('sales/selectCustomer', {'customer': person}, request('sales'))
page = post('sales/add', {'item': '2000000000015'}, page)
page = post('sales/addPayment', {'payment_type': 'نقدًا', 'amount_tendered': '37', 'complete_after_payment': '0'}, page)

def state(html):
    match = re.search(r'id="cart_(\d+)"', html)
    assert match is not None, 'register draft has no items'
    fields = Form(html, 'cart_' + match[1]).fields
    buttons = Form(html, 'buttons_form').fields
    tender = re.search(r'<table[^>]+id="payment_totals".*?</table>', html, re.S).group(0)
    return (fields.get('quantity'), 'id="remove_customer_button"' in html, tender,
            buttons.get('inventory_request_key'), buttons.get('checkout_review'))

before = state(request('sales'))
check(before[0] is not None and before[1] and '37' in before[2] and bool(before[3]),
      'live draft contains quantity, customer, cash tender and stable submission key')
tables = 'CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_collection_receipts,T_inventory,T_item_quantities'
anchor = db(tables)

for sale, query in [(1, '?compact=1'), (3, '')]:
    receipt = request(f'sales/receipt/{sale}{query}')
    check('pos-receipt-document' in receipt and 'TEST-P1-A' in receipt,
          f'historical document renders for sale {sale}')
    check(state(request('sales')) == before, f'reprinting {sale} leaves the checkout unchanged')

try:
    request('sales/receipt/99999999')
    raise AssertionError('missing sale returned a receipt')
except HTTPError as error:
    check(error.code == 404, 'missing receipt returns 404')
check(state(request('sales')) == before and db(tables) == anchor,
      'success and missing-receipt paths preserve session, stock and accounting records')
