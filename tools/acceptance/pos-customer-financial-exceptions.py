#!/usr/bin/env python3
"""Combined correction -> linked return acceptance. Fresh isolated loopback only."""
from pathlib import Path
from runpy import run_path
from decimal import Decimal as D
from urllib.parse import urlsplit
import json
import re

f = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, act, scalar, total, forbidden = (f[x] for x in ('h', 'act', 'scalar', 'total', 'forbidden'))
drawer, loc = f['drawer'], f['loc']
assert urlsplit(h.base).hostname in ('127.0.0.1', 'localhost') and re.fullmatch(r'pos_.*test.*', h.schema)
act('open', {'drawer_id': drawer, 'opening_cash': '10000'})
shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
fields = dict(f['customer_fields'], first_name='عميل اختبار التسويات', last_name='المالية')
cid = int(h.json_ok(h.post('customers/save', fields, h.request('customers')), 'new synthetic customer')['id'])
sku = '2000000000098'
h.json_ok(h.post('items/save', {'name': 'صنف اختبار التسويات', 'category': 'Fixture', 'item_number': sku,
    'description': '', 'tax_names[]': [''], 'tax_percents[]': [''], 'receiving_quantity': 1,
    'qty_per_pack': 1, 'unit_price': 100, 'cost_price': 60, 'reorder_level': 0, 'pack_name': 'piece',
    f'quantity_{loc}': 20}, h.request('items')), 'new synthetic item')
page = h.post('sales/selectCustomer', {'customer': cid}, h.request('sales'))
for i in range(10):
    page = h.post('sales/add', {'item': sku}, page)
form = h.fdata(page, 'buttons_form')
form.update(checkout_amount='0', checkout_method='cash', checkout_intent='credit')
body = h.post('sales/complete', form, page)
sale = int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}'))
outstanding = lambda: D(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'])
h.check(outstanding() == 1000 and h.stock()[sku] == 10, 'credit fixture 1,000 and stock -10')
original_sale = h.db(f'SELECT * FROM T_sales WHERE sale_id={sale}')
original_lines = h.db(f'SELECT * FROM T_sales_items WHERE sale_id={sale}')
f['collect'](f'collections/account/{cid}', 800, 'cash')
root = int(scalar('SELECT MAX(receipt_id) FROM T_customer_collection_receipts WHERE parent_receipt_id IS NULL'))
h.check(outstanding() == 200 and total(shift, 'cash') == 800, 'incorrect original collection recorded 800')
original_receipt = h.db(f'SELECT * FROM T_customer_collection_receipts WHERE receipt_id={root}')
path = f'collections/correction/{root}'
page = h.request(path)
key = re.search(r'name="key"[^>]*value="([^"]+)"', page)[1]
draft = dict(mode='correct', target=str(cid), amount='600', channel='cash', reference='', reason='تصحيح مبلغ الاختبار', key=key)
preview = h.post(path, draft, page)
digest = re.search(r'name="preview"[^>]*value="([^"]+)"', preview)[1]
h.check(outstanding() == 200 and total(shift, 'cash') == 800, 'preview performs no financial writes')
confirmed = dict(draft, preview=digest, confirm='1', acknowledged='1')
h.post(path, confirmed, preview)
new_receipt = int(scalar(f'SELECT replacement_receipt_id FROM T_customer_collection_corrections WHERE original_receipt_id={root}'))
h.check(outstanding() == 400 and total(shift, 'cash') == 600
        and h.db(f'SELECT * FROM T_customer_collection_receipts WHERE receipt_id={root}') == original_receipt,
        'atomic correction 800 -> 600, original receipt intact')
baseline = f['checksums']()
h.post(path, confirmed)
h.check(f['checksums']() == baseline, 'correction replay neither duplicates nor changes accounts')

# Original invoice remains immutable, return 500 reduces debt 400 and refunds cash 100.
page = h.post('sales/changeMode', {'mode':'return'}, h.request('sales'))
page = h.post('sales/add', {'item': f'POS {sale}'}, page)
line = re.search(r'id="cart_(\d+)"', page)[1]
edit = h.fdata(page, f'cart_{line}')
edit.update(quantity='-5', discount_type=0, discounted_total='')
page = h.post(f'sales/editItem/{line}', edit, page)
return_form = h.fdata(page, 'buttons_form')
return_form.update(return_channel='cash', return_reference='', return_confirmed='1')
if 'return_review' not in return_form:
    return_form['return_review'] = re.search(r'name="return_review"[^>]*value="([^"]+)"', page)[1]
res = h.post('sales/complete', return_form, page)
ret = int(scalar(f'SELECT MAX(return_sale_id) FROM T_pos_linked_returns WHERE original_sale_id={sale}'))
h.check(outstanding() == 0 and total(shift, 'cash') == 500 and h.stock()[sku] == 15
        and h.db(f'SELECT amount FROM T_customer_return_credits WHERE return_sale_id={ret}') == [['400.00']],
        'after correction, 500 return credits 400 debt and actually refunds 100 cash')
h.check(h.db(f'SELECT * FROM T_sales WHERE sale_id={sale}') == original_sale
        and h.db(f'SELECT * FROM T_sales_items WHERE sale_id={sale}') == original_lines
        and h.db(f'SELECT * FROM T_customer_collection_receipts WHERE receipt_id={root}') == original_receipt,
        'original invoice, line and collection are immutable')
h.check(h.db(f'SELECT kind,channel,amount FROM T_pos_cash_movements WHERE shift_id={shift} AND kind=\'return\' ORDER BY channel')
        == [['return','cash','-100.0000'],['return','debt','-400.0000']], 'separate debt and refund movement')
# Statement reads the true debt account, not a fictitious new sale for a correction.
statement = h.request(f'customers/statementPrint/{cid}?range=all')
h.check('correction' in statement.lower() or 'تصحيح' in statement or 'سند عكس القبض' in statement,
        'customer statement identifies correction as distinct financial event')
receipt_html = h.request(f'sales/receipt/{ret}')
model_match = re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>', receipt_html, re.S)
assert model_match, 'return receipt must have native PDF model'
document = json.loads(model_match[1])
pairs = {key: val for section in document['sections'] if section['type'] == 'summary' for key,val in section['values']}
h.check(h.money(pairs['تخفيض المديونية']) == 400 and h.money(pairs['النقد المسترد الموثق']) == 100,
        'return print model agrees with actual refund and debt credit')
before = f['checksums']()
# The return depends on the corrected receipt, so a fresh correction of it must stop safely.
conflict_path = f'collections/correction/{new_receipt}'
conflict_page = h.request(conflict_path)
conflict_key = re.search(r'name="key"[^>]*value="([^"]+)"', conflict_page)[1]
h.check(forbidden(lambda: h.post(conflict_path, dict(draft, key=conflict_key, amount='300'), conflict_page), 409)
        and f['checksums']() == before, 'correction after dependent return denied without partial writes')
version = int(scalar(f'SELECT version FROM T_pos_cash_shifts WHERE id={shift}'))
act('close', {'shift_id':shift, 'version':version, 'counted_cash':'10500', 'counted_bank':'0', 'counted_check':'0'})
h.check(h.db(f'SELECT expected_cash,counted_cash FROM T_pos_cash_shifts WHERE id={shift}') == [['10500.0000','10500.0000']],
        'combined financial exception reconciles the current cash shift')
print('Combined customer financial exceptions finished.', flush=True)
