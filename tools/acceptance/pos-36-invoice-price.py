#!/usr/bin/env python3
"""Create the POS-36 official SAR invoice in the app, price item and record new sale."""
import datetime as dt
import os
import re
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from zoneinfo import ZoneInfo

fx = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, request, post, check, json_ok, fdata, stock = (
    fx[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'json_ok', 'fdata', 'stock')
)
check(fx['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'}
      and bool(re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema))
      and db('SELECT DATABASE()') == [[schema]], 'POS-36 validate exact disposable fixture')
barcode = '2000000000015'
local_barcode = '2000000000022'
ref = os.environ['POS36_INVOICE_REFERENCE']
assert re.fullmatch(r'[A-Za-z0-9-]{1,80}', ref)
check(db('SELECT COUNT(*) FROM T_purchase_currency_invoices') == [['0']],
      'POS-36 populated legacy sample does not fabricate historical foreign purchase documents')
post('login', {'username': os.environ.get('POS_TEST_USERNAME', 'admin'),
               'password': os.environ.get('POS_TEST_PASSWORD', 'pointofsale')}, request('login'))
i = int(db(f"SELECT item_id FROM T_items WHERE item_number='{barcode}'")[0][0])
original = db('SELECT sale_id,line,item_unit_price,item_cost_price FROM T_sales_items ORDER BY sale_id,line')
purchases_before = stock()
items = lambda: {r[0]: Decimal(r[1]) for r in db(
    f"SELECT item_number,unit_price FROM T_items WHERE item_number IN ('{barcode}','{local_barcode}')")}
before = items()

def rate(value, reference):
    page = request('purchase-fx')
    fields = fdata(page, 'purchase-fx-form')
    fields.update(currency='SAR', rate=value, source_reference=reference)
    out = post('purchase-fx/record', fields, page)
    check(reference in out, f'POS-36 recorded authorized {value} YER/SAR quote')

rate('413', 'POS36-INITIAL-413')
fields = dict.fromkeys(('email', 'phone_number', 'address_1', 'address_2', 'city', 'state', 'zip', 'country',
                        'comments', 'gender', 'agency_name', 'category', 'account_number', 'tax_id'), '')
fields.update(first_name='Currency', last_name='Supplier', company_name='POS36 Supplier')
supplier = int(json_ok(post('suppliers/save', fields, request('suppliers')), 'POS-36 synthetic supplier')['id'])
page = post('receivings/changeMode', {'mode':'receive'}, request('receivings'))
page = post('receivings/selectSupplier', {'supplier':supplier}, page)
page = post('receivings/add', {'item':barcode}, page)
line = re.search(r'id="cart_(\d+)"',page)[1]
page = post(f'receivings/editItem/{line}', {'description':'', 'serialnumber':'', 'quantity':'250',
            'price':'150', 'receiving_quantity':'1', 'discount':'0', 'discount_type':'0'}, page)
key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
date = dt.datetime.now(ZoneInfo('Asia/Aden')).date().isoformat()
purchase = {'receiving_request_key':key, 'payment_type':'', 'purchase_currency':'SAR',
            'purchase_invoice_reference':ref, 'purchase_invoice_date':date, f'purchase_unit_price[{line}]':'0.4',
            f'purchase_discount[{line}]':'0', f'purchase_discount_type[{line}]':'fixed', f'purchase_charges[{line}]':'0'}
receipt = post('receivings/complete', purchase, page)
def header():
    return db(f"""SELECT currency_code, invoice_total, historical_yer_total, status
                 FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'""")
check(header() == [['SAR','100.0000','41300.0000','posted']] and ref in receipt
      and stock()[barcode] == purchases_before[barcode] + 250 and stock()[local_barcode] == purchases_before[local_barcode],
      'POS-36 native invoice posted 100 SAR at 413 with one stock receipt')
post('receivings/complete', purchase, receipt)
check(stock()[barcode] == purchases_before[barcode] + 250 and len(header()) == 1,
      'POS-36 same invoice cannot receive the goods twice')
rate('450', 'POS36-CURRENT-450')
check(items() == before and header()[0][2] == '41300.0000',
      'POS-36 later exchange rate does not change retail prices or invoice history')
page = post('fx-retail/settings', {'step':'10','enabled':'1'}, request('fx-retail'))
line_id = db(f"""SELECT l.line_id FROM T_purchase_currency_invoice_lines l
    JOIN T_purchase_currency_invoices h ON l.invoice_id=h.invoice_id WHERE h.invoice_reference='{ref}'
    AND l.item_id={i}""")[0][0]
page = post('fx-retail/source', {'item_id':str(i),'currency':'YER','cost':'','reference':'',
                                'invoice_line_id':line_id,'kind':'fixed','margin':'30'}, page)
preview = post('fx-retail/preview', {'items[]':[str(i)]}, page)
approval = fdata(preview, 'fx-approve-form')
check('210 YER' in preview and items() == before, 'POS-36 exact cost at 450 plus target 30 previews 210 before approval')
post('fx-retail/approve', {'request_key':approval['request_key'], f'choice[{i}]':'safe'}, preview)
check(items() == {barcode: Decimal(210), local_barcode:before[local_barcode]},
      'POS-36 owner approval updates affected item only')
page = post('sales/changeMode', {'mode':'sale'}, request('sales'))
page = post('sales/add', {'item':barcode}, page)
page = post('sales/addPayment', {'payment_type':fx['cash'], 'amount_tendered':'210', 'complete_after_payment':0}, page)
receipt = post('sales/complete', {}, page)
all_sales = db('SELECT sale_id,line,item_unit_price,item_cost_price FROM T_sales_items ORDER BY sale_id,line')
check(all_sales[:-1] == original and Decimal(all_sales[-1][2]) == 210 and 'TEST-P1-A' in receipt,
      'POS-36 new sale uses approved price; rows for completed sales never change')
