#!/usr/bin/env python3
"""Verified invoice-to-price source. Run after isolated pos-32-invoices.py."""
import json
import re
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

fixture = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, get, post, check, fdata = (
    fixture[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'fdata')
)
assert fixture['urlsplit'](base).hostname in ('127.0.0.1', 'localhost')
assert re.fullmatch(r'pos\w*acceptance\w*', schema) and db('SELECT DATABASE()') == [[schema]]
assert db('SELECT COUNT(*) FROM T_fx_retail_batches') == [['0']]
post('login', {'username':'admin','password':'pointofsale'}, get('login'))
line, item, invoice, receiving = db("""SELECT l.line_id,l.item_id,h.invoice_id,h.receiving_id
    FROM T_purchase_currency_invoice_lines l JOIN T_purchase_currency_invoices h USING(invoice_id)
    WHERE h.invoice_reference='POS32-USD' AND h.status='posted'""")[0]
other = db(f'SELECT item_id FROM T_items WHERE item_id <> {int(item)} LIMIT 1')[0][0]

def source(item_id):
    return post('fx-retail/source', {'item_id':item_id,'invoice_line_id':line,'currency':'YER','cost':'4',
                'reference':'Do not trust these client source values','kind':'fixed','margin':'50'}, get('fx-retail'))

lookup = get('fx-retail?q=POS32+Packed+stock')
check('fx-invoice-line' in lookup and 'POS32-USD' in lookup, 'posted document is offered for the matching stock item')
try:
    source(other)
except HTTPError as exc:
    check(exc.code == 409, 'wrong item cannot claim a different invoice line')
else:
    raise AssertionError('wrong invoice item accepted')

source(item)
saved = db(f"""SELECT source_invoice_line_id,source_reference,source_cost,currency_code
    FROM T_fx_retail_sources WHERE item_id={int(item)}""")[0]
check(saved == [line, f'#{invoice} / POS32-USD', '2.76666667', 'USD'],
      'uses verified line net 33.20 USD divided by 12 base units; ignores form currency, cost and reference')
preview = post('fx-retail/preview', {'items[]':[item]}, get('fx-retail'))
check('POS32-USD' in preview and '2.76666667 USD' in preview, 'preview identifies original supplier document and exact unit-cost snapshot')
fields = fdata(preview, 'fx-approve-form')
fields[f'choice[{item}]'] = 'safe'
published = post('fx-retail/approve', fields, preview)
check('fx-batch-lines' in published and 'POS32-USD' not in published and '2.76666667' not in published,
      'printable shelf list excludes source invoice and cost')
raw = json.loads(db('SELECT payload FROM T_fx_retail_batches WHERE batch_id=1')[0][0])[0]
check(int(raw['document']['invoice_id']) == int(invoice) and int(raw['document']['line_id']) == int(line),
      'audit log pins the supplier document and line to the published price')

# Prepare another preview before trusted invoice reversal.
preview = post('fx-retail/preview', {'items[]':[item]}, get('fx-retail'))
fields = fdata(preview, 'fx-approve-form')
fields[f'choice[{item}]'] = 'safe'
post(f'receivings/delete/{int(receiving)}', {'reason':'POS33 isolated verified source void'}, get('receivings'))
check(db(f'SELECT status FROM T_purchase_currency_invoices WHERE invoice_id={int(invoice)}') == [['void']],
      'verified source invoice was actually reversed through the receiving UI')
try:
    post('fx-retail/approve', fields, preview)
except HTTPError as exc:
    check(exc.code == 409, 'invoice reversal invalidates preview atomically')
else:
    raise AssertionError('reversed invoice price preview accepted')
rejected = post('fx-retail/preview', {'items[]':[item]}, get('fx-retail'))
check('فاتورة المصدر معكوسة' in rejected and f'id="fx-choice-{item}"' not in rejected
      and db('SELECT COUNT(*) FROM T_fx_retail_batches') == [['1']],
      'reversed source disables future offers without altering any existing batch')
