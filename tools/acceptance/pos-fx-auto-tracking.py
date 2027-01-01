#!/usr/bin/env python3
"""Run against a freshly migrated empty, isolated acceptance database."""
import datetime as dt
import re
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from zoneinfo import ZoneInfo

fixture = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, get, post, check, form, json_ok = (fixture[k] for k in ('db', 'request', 'post', 'check', 'fdata', 'json_ok'))
schema = fixture['schema']
assert fixture['urlsplit'](fixture['base']).hostname in ('127.0.0.1', 'localhost')
assert re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema) and db('SELECT DATABASE()') == [[schema]]
assert db('SELECT (SELECT COUNT(*) FROM T_purchase_currency_invoices),(SELECT COUNT(*) FROM T_sales),(SELECT COUNT(*) FROM T_items)') == [['0','0','0']]
post('login', {'username': 'admin', 'password': 'pointofsale'}, get('login'))
foreign, local = '2000000000015', '2000000000022'
conf = get('config')
locale = form(conf, 'locale_config_form')
locale.update(language='ar-EG:arabic', number_locale='en_US', currency_symbol='ر.ي', currency_code='YER',
              timezone='Asia/Aden', dateformat='Y-m-d', timeformat='H:i:s', currency_decimals='0',
              tax_decimals='2', quantity_decimals='0', cash_decimals='0', country_codes='YE',
              payment_reference_code_min='3', payment_reference_code_max='40')
locale.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', locale, conf), 'Arabic and YER')
loc = int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0 LIMIT 1')[0][0])
for sku, label, cost, price in [(foreign, 'FX Fixture A', 150, 200), (local, 'FX Fixture B', 450, 600)]:
    json_ok(post('items/save', {'name': label, 'category': 'FX acceptance', 'item_number': sku, 'description': '',
        'tax_names[]': [''], 'tax_percents[]': [''], 'receiving_quantity': 1, 'qty_per_pack': 1,
        'unit_price': price, 'cost_price': cost, 'reorder_level': 0, 'pack_name': 'piece',
        f'quantity_{loc}': 20}, get('items')), label)
sale = post('sales/changeMode', {'mode': 'sale'}, get('sales'))
sale = post('sales/add', {'item': foreign}, sale)
sale = post('sales/addPayment', {'payment_type': fixture['cash'], 'amount_tendered': '200', 'complete_after_payment': 0}, sale)
post('sales/complete', {}, sale)
check(db('SELECT COUNT(*) FROM T_sales_items') == [['1']], 'created one historical sales line')
item = int(db(f"SELECT item_id FROM T_items WHERE item_number='{foreign}'")[0][0])
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date()
post('fx-retail/settings', {'step': '10', 'enabled': '1'}, get('fx-retail'))

def rate(value, ref):
    page = get('purchase-fx')
    fields = form(page, 'purchase-fx-form')
    fields.update(currency='SAR', rate=value, source_reference=ref)
    return post('purchase-fx/record', fields, page)

def supplier(name):
    fields = dict.fromkeys(('email', 'phone_number', 'address_1', 'address_2', 'city', 'state', 'zip', 'country',
                            'comments', 'gender', 'agency_name', 'category', 'account_number', 'tax_id'), '')
    fields.update(first_name='Currency', last_name='Supplier', company_name=name)
    return int(json_ok(post('suppliers/save', fields, get('suppliers')), name)['id'])

def receive(supplier_id, barcode, currency, price, ref, date=today):
    page = post('receivings/changeMode', {'mode': 'receive'}, get('receivings'))
    page = post('receivings/selectSupplier', {'supplier': supplier_id}, page)
    page = post('receivings/add', {'item': barcode}, page)
    line = re.search(r'id="cart_(\d+)"', page)[1]
    key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
    post('receivings/complete', {'receiving_request_key': key, 'payment_type': '',
         'purchase_currency': currency, 'purchase_invoice_reference': ref, 'purchase_invoice_date': date.isoformat(),
         f'purchase_unit_price[{line}]': price, f'purchase_discount[{line}]': '0',
         f'purchase_discount_type[{line}]': 'fixed', f'purchase_charges[{line}]': '0'}, page)
    check(db(f"SELECT status FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'") == [['posted']],
          f'{ref} posted via receiving')

def source():
    return db(f"""SELECT currency_code,source_cost,margin_kind,margin_target,revision
        FROM T_fx_retail_sources WHERE item_id={item}""")[0]

def prices():
    return [Decimal(row[0]) for row in db(f"SELECT unit_price FROM T_items WHERE item_number IN ('{foreign}','{local}') ORDER BY item_number")]

history = db('SELECT sale_id,line,item_unit_price,item_cost_price FROM T_sales_items ORDER BY sale_id,line')
start_prices = prices()
main = supplier('FX Auto Supplier')
other = supplier('FX Alternate Supplier')
check('AUTO-SAR-413' in rate('413', 'AUTO-SAR-413'), 'recorded opening exchange rate')
receive(main, foreign, 'SAR', '0.4000', 'AUTO-SAR-01')
check(source() == ['SAR', '0.40000000', 'fixed', '50.00000000', '1'] and prices() == start_prices,
      'posted purchase enrolls SKU and snapshots original YER margin without publishing')
receive(main, local, 'YER', '450', 'AUTO-YER-01')
check(db('SELECT COUNT(*) FROM T_fx_retail_sources') == [['1']], 'local purchase is not auto-enrolled')
check('fx-retail?currency=SAR' in rate('450', 'AUTO-SAR-450'), 'saving rate links the owner to the matching currency queue')
page = get('fx-retail?currency=SAR')
check('230 YER' in page and '15%' in page and prices() == start_prices,
      'automatic queue shows proposed 230 and 15 percent increase before publication')
check('AUTO-SAR-01' not in get('fx-retail?currency=USD').split('id="fx-proposals-title"', 1)[-1].split('</section>', 1)[0],
      'USD queue does not include a SAR proposal')
approval = form(page, 'fx-approve-form')
check('AUTO-SAR-400' in rate('400', 'AUTO-SAR-400'), 'records a competing lower rate')
try:
    post('fx-retail/approve', {'request_key': approval['request_key'], f'choice[{item}]': 'safe'}, page)
except HTTPError as exc:
    check(exc.code == 409 and prices() == start_prices, 'rate change invalidates old preview before write')
else:
    raise AssertionError('stale preview unexpectedly accepted')
page = get('fx-retail?currency=SAR')
approval = form(page, 'fx-approve-form')
post('fx-retail/approve', {'request_key': approval['request_key'], f'choice[{item}]': 'custom',
     f'custom_price[{item}]': '٢٢٥'}, page)
check(prices() == [Decimal(225), start_prices[1]], 'explicit custom Arabic-digit price updates only selected SKU')
page = get('fx-retail?currency=SAR')
check('210 YER' in page and '-15 YER' in page, 'lower proposal is shown after the new custom shelf price')
receive(main, foreign, 'SAR', '0.5000', 'AUTO-SAR-02')
check(source() == ['SAR', '0.50000000', 'fixed', '50.00000000', '2'],
      'same supplier and currency update source and retain original margin')
receive(other, foreign, 'SAR', '0.9000', 'AUTO-SUPPLIER-REVIEW')
check(source() == ['SAR', '0.50000000', 'fixed', '50.00000000', '2']
      and 'AUTO-SUPPLIER-REVIEW' in get('fx-retail?tab=attention') and prices() == [Decimal(225), start_prices[1]],
      'alternative supplier is queued for review without silently switching cost or price')
check(history == db('SELECT sale_id,line,item_unit_price,item_cost_price FROM T_sales_items ORDER BY sale_id,line'),
      'earlier sales retain prices and costs')
