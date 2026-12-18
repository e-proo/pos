#!/usr/bin/env python3
"""POS-18 checkout integration, isolated DB and two concurrent HTTP sessions."""
import concurrent.futures
import json
import os
import pathlib
import re
import runpy
import threading
from urllib.error import HTTPError

fixture = pathlib.Path(__file__).with_name('pos-phase1.py')
owner = runpy.run_path(str(fixture))
cashier_a = runpy.run_path(str(fixture))
cashier_b = runpy.run_path(str(fixture))
check, db = owner['check'], owner['db']
base = owner['base']
schema = owner['schema']
assert re.fullmatch(r'pos\w*acceptance\w*', schema)
assert owner['urlsplit'](base).hostname == '127.0.0.1'
check(db('SELECT DATABASE()') == [[schema]], 'POS-18 exact disposable schema')
check(db('SELECT COUNT(*) FROM T_sales') == [['0']], 'POS-18 empty test ledger')

BAR = '2000000000015'
POLICY_KEY = os.environ.get('POS18_POLICY_KEY', 'inventory_sale_policy')
MODES = dict(block=os.environ.get('POS18_POLICY_BLOCK', 'block'),
             warn=os.environ.get('POS18_POLICY_WARN', 'warn'))
assert re.fullmatch(r'[a-z_0-9]+', POLICY_KEY) and all(re.fullmatch(r'[a-z_0-9]+', m) for m in MODES.values())

def login(session):
    response = session['post']('login', {'username':'admin', 'password':'pointofsale'}, session['request']('login'))
    check('login-form' not in response, 'POS-18 cashier session authenticated')

for s in (owner, cashier_a, cashier_b):
    login(s)
get, post, json_ok = owner['request'], owner['post'], owner['json_ok']
loc = int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
item = json_ok(post('items/save', {
    'name':'POS18 Milk', 'category':'POS18', 'item_number':BAR, 'description':'',
    'tax_names[]':[''], 'tax_percents[]':[''], 'receiving_quantity':30, 'qty_per_pack':1,
    'unit_price':200, 'cost_price':150, 'reorder_level':4, 'pack_name':'piece',
    f'quantity_{loc}':5
}, get('items')), 'POS-18 synthetic item with configured pack 30')
item_id = int(db(f"SELECT item_id FROM T_items WHERE item_number='{BAR}'")[0][0])
conf = get('config')
site = owner['fdata'](conf, 'invoice_config_form')
site['invoice_enable'] = '1'
json_ok(post('config/saveInvoice', site, conf), 'POS-18 enable invoices in fixture')
cust_form = dict(first_name='POS18',last_name='Customer',email='',phone_number='',address_1='',address_2='',city='',state='',zip='',country='',comments='',tax_id='',account_number='',company_name='',discount='',package_id='',sales_tax_code_id='',date=owner['dt'].datetime.now().strftime('%m/%d/%Y %H:%M:%S'),employee_id=1)
customer_id = int(json_ok(post('customers/save',cust_form,get('customers')), 'POS-18 synthetic invoice customer')['id'])

def configure(mode):
    if os.environ.get('POS18_RUN_BASELINE') != '1':
        path = 'config/inventoryPolicy'
        post(path, {'mode': MODES[mode]}, get(path))
        check(db(f"SELECT value FROM T_app_config WHERE `key`='{POLICY_KEY}'") == [[MODES[mode]]], f'POS-18 policy toggled by owner endpoint: {mode}')

def heal(qty):
    assert isinstance(qty, int)
    db(f'UPDATE T_item_quantities SET quantity={qty} WHERE item_id={item_id} AND location_id={loc}')

def stock():
    return owner['Decimal'](db(f'SELECT quantity FROM T_item_quantities WHERE item_id={item_id} AND location_id={loc}')[0][0])

def prepare(session, qty, invoice=False):
    page = session['post']('sales/changeMode', {'mode': 'sale_invoice' if invoice else 'sale'}, session['request']('sales'))
    if invoice:
        page = session['post']('sales/selectCustomer',{'customer':customer_id},page)
    for _ in range(qty):
        page = session['post']('sales/add', {'item': BAR}, page)
    if not invoice:
        page = session['post']('sales/addPayment', {'payment_type':os.environ.get('POS18_CASH','Cash'), 'amount_tendered':qty*200, 'complete_after_payment':0}, page)
    return page

def complete(session, fields=None, page=None):
    fields = dict(fields or {})
    if page and (match := re.search(r'name=["\']inventory_request_key["\'] value=["\']([^"\']+)', page)):
        fields.setdefault('inventory_request_key', match.group(1))
    elif os.environ.get('POS18_RUN_BASELINE') != '1' and 'inventory_request_key' not in fields:
        raise AssertionError('checkout did not expose request key')
    try:
        return 200, session['post']('sales/complete', fields, page)
    except HTTPError as exc:
        return exc.code, exc.read().decode('utf-8')

def reset(session):
    session['post']('sales/cancel',{},session['request']('sales'))

def snapshot():
    rows = db("SELECT (SELECT COUNT(*) FROM T_sales), (SELECT COUNT(*) FROM T_sales_payments), "
              "(SELECT COUNT(*) FROM T_customer_receivables), "
              "(SELECT COUNT(*) FROM T_inventory WHERE trans_comment LIKE 'POS %')")
    return tuple(int(value) for value in rows[0])

def race(mode, invoices=False):
    configure(mode)
    heal(5)
    reset(cashier_a)
    reset(cashier_b)
    pages = [prepare(cashier_a, 4, invoices), prepare(cashier_b, 3, invoices)]
    before = snapshot()
    barrier = threading.Barrier(2)
    def send(s, p):
        barrier.wait(timeout=8)
        return complete(s, page=p)
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        first = pool.submit(send,cashier_a,pages[0])
        second = pool.submit(send,cashier_b,pages[1])
        outcomes = [first.result(), second.result()]
    delta = tuple(b-a for a,b in zip(before,snapshot()))
    if mode == 'block':
        check(delta == ((1,0,1,1) if invoices else (1,1,0,1)) and stock() in {1,2},
              'POS-18 concurrent approvals: one committed, no orphan cash/debt/stock movement',
              [stock(),delta,[status for status, _ in outcomes]])
    else:
        check(delta == ((2,0,2,2) if invoices else (2,2,0,2)) and stock() == -2,
              'POS-18 concurrent approvals: both committed and stock −2',
              [stock(),delta,[status for status, _ in outcomes]])

configure('warn')
if os.environ.get('POS18_RUN_BASELINE') == '1':
    race('warn')
else:
    race('block')
    race('block',True)
    race('warn')
    configure('block'); heal(5); reset(cashier_a)
    before = snapshot()
    complete(cashier_a,page=prepare(cashier_a,5))
    check(stock()==0 and snapshot()[0]-before[0]==1, 'POS-18 exact zero allowed despite reorder threshold')
    configure('warn')
    reset(cashier_a)
    form = get('config')
    values = owner['fdata'](form, 'general_config_form')
    values['receiving_calculate_average_price'] = '1'
    json_ok(post('config/saveGeneral', values, form), 'POS-18 receipt average enabled')
    for _ in range(3):
        heal(0)
        db(f'UPDATE T_items SET cost_price=150 WHERE item_id={item_id}')
        sale_page = prepare(cashier_a, 5)
        rc = cashier_b['post']('receivings/add', {'item':BAR}, cashier_b['request']('receivings'))
        line = re.search(r'id="cart_(\d+)"', rc).group(1)
        rc = cashier_b['post']('receivings/editItem/' + line, {
            'description':'', 'serialnumber':'', 'quantity':'1', 'receiving_quantity':'30',
            'price':'180', 'discount':'0', 'discount_type':'0',
        }, rc)
        key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', rc).group(1)
        sale_before = snapshot()
        receipt_before = int(db('SELECT COUNT(*) FROM T_receivings')[0][0])
        barrier = threading.Barrier(2)
        def sell():
            barrier.wait(timeout=8)
            return complete(cashier_a, page=sale_page)
        def receive():
            barrier.wait(timeout=8)
            return cashier_b['post']('receivings/complete', {'receiving_request_key':key, 'payment_type':'Cash'}, rc)
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            sale_future, receipt_future = pool.submit(sell), pool.submit(receive)
            sale_status, receipt_body = sale_future.result()[0], receipt_future.result()
        check(sale_status==200 and 'RECV ' in receipt_body and stock()==25
              and tuple(b-a for a,b in zip(sale_before,snapshot()))==(1,1,0,1)
              and int(db('SELECT COUNT(*) FROM T_receivings')[0][0])==receipt_before+1
              and db('SELECT trans_inventory FROM T_inventory WHERE trans_comment LIKE "RECV %" ORDER BY trans_id DESC LIMIT 1')==[['30.000']],
              'POS-18 concurrent sale and carton intake commit once each, balance 25')
        catalogue = float(db(f'SELECT cost_price FROM T_items WHERE item_id={item_id}')[0][0])
        purchase_price = float(db('SELECT item_unit_price FROM T_receivings_items ORDER BY receiving_id DESC LIMIT 1')[0][0])
        sale_price = float(db('SELECT item_cost_price FROM T_sales_items ORDER BY sale_id DESC LIMIT 1')[0][0])
        check(catalogue in {150,180} and purchase_price == 180 and sale_price == 150,
              'POS-18 simultaneous moving-average path preserves cart cost, coherent catalogue and receiving price',
              [catalogue,purchase_price,sale_price])
print('POS-18 concurrency harness finished')
