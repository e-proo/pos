#!/usr/bin/env python3
"""Quick receiving end-to-end; requires fresh disposable checkout and MariaDB."""
from concurrent.futures import ThreadPoolExecutor
from html import unescape
from datetime import date, timedelta
from pathlib import Path
from runpy import run_path
from threading import Barrier
from urllib.error import HTTPError
import json
import re

helpers = Path(__file__).with_name('pos-phase1.py')
ctx = run_path(str(helpers))
db, check, get, post, json_ok = (ctx[n] for n in ('db', 'check', 'request', 'post', 'json_ok'))
check(re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', ctx['schema'])
      and ctx['urlsplit'](ctx['base']).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[ctx['schema']]], 'POS-21 explicit loopback disposable database')
check(db('SELECT COUNT(*) FROM T_quick_receipts') == [['0']], 'POS-21 clean quick receiving fixture')
login = get('login')
credentials = {'username': 'admin', 'password': 'pointofsale'}
post('login', credentials, login)
config = ctx['fdata'](get('config'), 'locale_config_form')
config.update(language='ar-EG:arabic', number_locale='en_US', currency_symbol='ر.ي', currency_code='YER',
              timezone='Asia/Aden', dateformat='Y-m-d', timeformat='H:i:s', currency_decimals='0',
              tax_decimals='2', quantity_decimals='0', cash_decimals='0', country_codes='YE',
              payment_reference_code_min='3', payment_reference_code_max='40')
config.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', config, get('config')), 'POS-21 Arabic locale')
supplier_fields = dict.fromkeys(('email', 'phone_number', 'address_1', 'address_2', 'city', 'state',
                                 'zip', 'country', 'comments', 'gender', 'agency_name', 'category',
                                 'account_number', 'tax_id'), '')
supplier_fields.update(first_name='Stock', last_name='Supplier', company_name='POS21 Supplier')
supplier = int(json_ok(post('suppliers/save', supplier_fields, get('suppliers')), 'POS-21 synthetic supplier')['id'])
location = int(db('SELECT MIN(location_id) FROM T_stock_locations WHERE deleted=0')[0][0])
item = int(json_ok(post('items/save', {
    'name': 'POS21 Milk', 'category': 'POS21', 'item_number': '2000000000214', 'description': '',
    'tax_names[]': [''], 'tax_percents[]': [''], 'receiving_quantity': '30', 'qty_per_pack': '1',
    'unit_price': '400', 'cost_price': '300', 'reorder_level': '0', 'pack_name': 'piece',
    f'quantity_{location}': '0',
}, get('items')), 'POS-21 item fixture')['id'])
db(f'UPDATE T_item_quantities SET quantity=-5 WHERE item_id={item} AND location_id={location}')
page = get('quick_receipts')
check('الاستلام السريع' in page and 'id="quick-receipt-draft"' in page, 'POS-21 authenticated Arabic draft form')
lookups = [json.loads(get('quick_receipts/supplierMatches?term=POS21')), json.loads(get('quick_receipts/stockMatches?term=2000000000214'))]
check(any(int(row['value']) == supplier for row in lookups[0])
      and any(int(row['value']) == item for row in lookups[1])
      and json.loads(get('quick_receipts/stockMatches?term=P')) == [],
      'POS-21 bounded supplier and barcode lookup, no single-character enumeration')
arrival = unescape(re.search(r'name="effective_at" value="([^"]+)"', page)[1])
invoice_date = arrival[:10]
fields = {'supplier_id': supplier, 'item_id': item, 'location_id': location, 'receiving_reference': 'LOAD-1-L1',
          'units_received': '1', 'effective_at': arrival, 'provisional_unit_cost': '325.5000'}

def send(verb, fields=None, f=post):
    return json.loads(f('quick_receipts/' + verb + '?format=json', fields or {}))

def expect(verb, fields, code, key):
    try:
        send(verb, fields)
    except HTTPError as e:
        check(e.code == code and json.loads(e.read())['error'] == key, f'POS-21 {verb} rejects {key}')
    else:
        raise AssertionError(f'{verb} not rejected')

def quantity():
    return db(f'SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id={location}')[0][0]

def net_movements():
    return db(f"SELECT trans_comment, trans_inventory FROM T_inventory WHERE trans_items={item} "
              "AND trans_comment LIKE 'QUICK RECV%' ORDER BY trans_id")

def two_connections(action, payload):
    contexts = [run_path(str(helpers)), run_path(str(helpers))]
    for c in contexts:
        c['post']('login', credentials, c['request']('login'))
        c['request']('quick_receipts')
    barrier = Barrier(2)

    def call(c):
        barrier.wait(timeout=10)
        try:
            return send(action, payload, c['post'])['id']
        except HTTPError as error:
            raise AssertionError((action, error.code, error.read().decode())) from error

    with ThreadPoolExecutor(max_workers=2) as pool:
        return list(pool.map(call, contexts))

first, second = two_connections('draft', fields)
check(first == second and quantity() == '-5.000' and net_movements() == [],
      'POS-21 parallel duplicate drafts resolve one ID and have no stock effect')
expect('draft', fields | {'units_received': '2'}, 409, 'reference_conflict')
db(f'UPDATE T_items SET receiving_quantity=12 WHERE item_id={item}')
draft = json.loads(get(f'quick_receipts/view/{first}?format=json'))['receipt']
check(draft['state'] == 'draft' and draft['pack_factor'] == '30.000'
      and draft['base_quantity'] == '30.000' and draft['authorised_by'] is None,
      'POS-21 captured pack factor survives catalogue change')
db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='quick_receiving_manage'")
expect(f'authorise/{first}', {}, 403, 'forbidden')
db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES ('quick_receiving_manage',1,'--')")
check(two_connections(f'authorise/{first}', {}) == [first, first] and quantity() == '25.000'
      and net_movements() == [[f'QUICK RECV {first}', '30.000']],
      'POS-21 two approval sessions commit one +30 stock movement; -5 becomes 25')
check(db(f'SELECT cost_price FROM T_items WHERE item_id={item}') == [['300.00']],
      'POS-21 no implicit catalogue valuation change on approval')
inv1 = {'invoice_reference': 'SUP-INV-1', 'invoice_date': invoice_date, 'base_quantity': '12', 'net_unit_price': '350.1250'}
inv2 = inv1 | {'invoice_reference': 'SUP-INV-2', 'base_quantity': '18'}
send(f'invoice/{first}', inv1)
send(f'invoice/{first}', inv1)
expect(f'invoice/{first}', inv1 | {'base_quantity': '13'}, 409, 'reference_conflict')
expect(f'invoice/{first}', inv2 | {'base_quantity': '19'}, 409, 'allocation_exceeds')
send(f'invoice/{first}', inv2)
lines = json.loads(get(f'quick_receipts/view/{first}?format=json'))['invoice_lines']
check([line['base_quantity'] for line in lines] == ['12.000', '18.000']
      and [line['net_unit_price'] for line in lines] == ['350.1250', '350.1250']
      and quantity() == '25.000' and len(net_movements()) == 1,
      'POS-21 partial/full invoices are immutable, audited and do not add stock')
expect(f'reverse/{first}', {'reason': 'returned before stocking'}, 409, 'linked_reversal')
for position, line in enumerate(lines):
    action = f"reverseInvoice/{first}/{line['invoice_line_id']}"
    credit = {'credit_reference': f'SUP-CREDIT-{position}', 'reason': 'supplier cancelled this allocation'}
    send(action, credit)
    send(action, credit)
    if position == 0:
        expect(f'reverse/{first}', {'reason': 'returned before stocking'}, 409, 'linked_reversal')
check(db('SELECT COUNT(*) FROM T_quick_invoice_line_reversals') == [['2']] and len(net_movements()) == 1,
      'POS-21 two exact cancellations retain original invoice lines and add no stock movement')
reason = {'reason': 'returned before stocking'}
expect(f'reverse/{first}', reason, 409, 'would_create_deficit')
check(quantity() == '25.000' and len(net_movements()) == 1, 'POS-21 reversal cannot create an inventory deficit')
native = post('receivings/add', {'item': '2000000000214'}, get('receivings'))
native_key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', native)[1]
post('receivings/complete', {'receiving_request_key': native_key, 'payment_type': 'Cash'}, native)
check(quantity() == '37.000', 'POS-21 actual independent +12 intake restores cover for reversal')
check(two_connections(f'reverse/{first}', reason) == [first, first] and quantity() == '7.000'
      and net_movements() == [[f'QUICK RECV {first}', '30.000'], [f'QUICK RECV REV {first}', '-30.000']],
      'POS-21 two reversal sessions commit exactly one -30 compensation')
proof = json.loads(get(f'quick_receipts/view/{first}?format=json'))
check(proof['receipt']['state'] == 'reversed' and proof['receipt']['reversal_reason'] == reason['reason']
      and proof['receipt']['reversal_movement_id'] and all(line['reversed_at'] for line in proof['invoice_lines']),
      'POS-21 original receipt, actors, invoice allocations and credits remain traceable')


historic_day = (date.fromisoformat(invoice_date) - timedelta(days=1)).isoformat()
late = send('draft', fields | {'receiving_reference': 'LOAD-HIST-L1', 'effective_at': historic_day + 'T08:00'})['id']
historic_fields = {'historical_reason': 'Owner-reviewed historical intake'}
expect(f'authorise/{late}', historic_fields, 409, 'historical_window')
check(quantity() == '7.000', 'POS-21 closed historical approval leaves stock unchanged')
if db("SHOW TABLES LIKE 'T_inventory_history_window'"):
    window = {'kind': 'open', 'effective_date': historic_day, 'reason': 'Open synthetic receiving window'}
    post('receivings/stockWindow?format=json', window, get('receivings/stockControl'))
    expect(f'authorise/{late}', {}, 409, 'historical_window')
    send(f'authorise/{late}', historic_fields)
    check(db(f"SELECT trans_effective_date,DATE(trans_date) FROM T_inventory WHERE trans_comment='QUICK RECV {late}'")
          == [[historic_day, invoice_date]], 'POS-21 open historical window retains actual recorded date and previous effective date')
    send(f'reverse/{late}', {'reason': 'historical receipt correction today'})
    check(db(f"SELECT trans_effective_date,DATE(trans_date) FROM T_inventory WHERE trans_comment='QUICK RECV REV {late}'")
          == [['NULL', invoice_date]] and quantity() == '7.000',
          'POS-21 historical reversal books today rather than overwriting original time')
