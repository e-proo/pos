#!/usr/bin/env python3
"""Actual authenticated financial operations before/after a disposable update.
Windows: exact hosted manager installation only. Linux: separate synthetic
loopback test database for rehearsing HTTP and accounting (not update proof).
All direct DB queries are read-only. No production customer or shop data.
"""
import datetime as dt
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from decimal import Decimal as D
from urllib.parse import urlsplit

# Real Arabic assertions remain unchanged; a Windows redirected CP1252
# console must not abort the test when displaying diagnostic text.
sys.stdout.reconfigure(errors='backslashreplace')
sys.stderr.reconfigure(errors='backslashreplace')

assert len(sys.argv) == 2 and sys.argv[1] in ('before', 'after')
mode = sys.argv[1]
windows = os.name == 'nt'
if windows:
    root = Path(os.environ['POS56_SCHEMA_FIXTURE_ROOT'])
    assert os.environ.get('GITHUB_ACTIONS') == 'true'
    assert str(root) == 'C:\\POSLabMgr' + os.environ['GITHUB_RUN_ID']
    state = json.loads((root / 'control' / 'installed.json').read_text(encoding='utf-8'))
    database = state['database']
    assert re.fullmatch(r'pos_(?:initial|candidate)_[a-f0-9]{12}', database)
    assert state['sequence'] == (2 if mode == 'before' else 3)
    os.environ['POS_URL'] = state['url']
    assert urlsplit(state['url']).hostname == '127.0.0.1' and urlsplit(state['url']).port == 18091
else:
    database = os.environ['POS_ACCEPTANCE_DATABASE']
    assert re.fullmatch(r'pos_pos56_financial_rehearsal_(?:test|local_test)_[0-9]+', database)
    assert urlsplit(os.environ['POS_URL']).hostname == '127.0.0.1'
spec = importlib.util.spec_from_file_location('phase1', Path(__file__).with_name('pos-phase1.py'))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
base_db = h.db
def db(q):
    assert q.lstrip().upper().startswith('SELECT '), 'read-only assertion'
    if not windows:
        return base_db(q)
    command = [str(root / 'runtime' / 'mariadb' / 'bin' / 'mariadb.exe'),
               '--defaults-file=' + str(root / 'config' / 'admin' / 'root-client.ini'),
               '--default-character-set=utf8mb4', '--database=' + database, '--batch', '--raw',
               '--skip-column-names', '--execute=' + q.replace('T_', 'ospos_')]
    return [line.split('\t') for line in subprocess.check_output(command, encoding='utf-8').splitlines()]
h.db = db
assert db('SELECT DATABASE()') == [[database]]
baseline = 4 if windows else 0
if mode == 'before':
    assert h.sales_count() == baseline
    assert db('SELECT COUNT(*) FROM T_customers') == [['0']]
    assert db('SELECT COUNT(*) FROM T_purchase_currency_invoices') == [['0']]
    assert db('SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL') == [['0']]
auth = h.post('login', {'username':'admin', 'password':'Fixture-Admin-Only-2026!' if windows else 'pointofsale'}, h.request('login'))
assert 'id="login-form"' not in auth
today = dt.datetime.now(dt.timezone(dt.timedelta(hours=3))).date().isoformat()
def val(q): return db(q)[0][0]
def cash_action(action, fields): return h.post('cash_drawers/' + action, fields, h.request('cash_drawers'))
def verify(v, expected, label): h.check(D(v) == D(expected), label, v)
def document(html):
    m = re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>', html, re.S)
    assert m, 'print projection missing'
    return json.loads(m[1])
def summary(html):
    return {key: value for part in document(html)['sections'] if part['type'] == 'summary' for key,value in part['values']}
def stmt(cid): return D(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'])
def stock(sku): return h.stock()[sku]
def open_shift(drawer, opening):
    cash_action('open', {'drawer_id':drawer, 'opening_cash':str(opening)})
    return int(val('SELECT id FROM T_pos_cash_shifts WHERE closed_at IS NULL'))
def close_shift(shift, counted):
    version = val(f'SELECT version FROM T_pos_cash_shifts WHERE id={shift}')
    cash_action('close', {'shift_id':shift, 'version':version, 'counted_cash':str(counted), 'counted_bank':'0','counted_check':'0'})
    assert db(f'SELECT closed_at IS NOT NULL FROM T_pos_cash_shifts WHERE id={shift}') == [['1']]
    row = db(f'SELECT expected_cash,counted_cash FROM T_pos_cash_shifts WHERE id={shift}')[0]
    assert [D(v) for v in row] == [D(counted),D(counted)], row
    return row
def movement(shift, channel):
    return D(val(f"SELECT COALESCE(SUM(amount),0) FROM T_pos_cash_movements WHERE shift_id={shift} AND channel='{channel}'"))
def checkout(cid, sku, count, amount, intent):
    page = h.post('sales/selectCustomer', {'customer':cid}, h.request('sales'))
    for _ in range(count): page = h.post('sales/add', {'item':sku}, page)
    form = h.fdata(page, 'buttons_form')
    form.update(checkout_amount=str(amount), checkout_method='cash', checkout_intent=intent)
    res = h.post('sales/complete', form, page)
    assert 'receipt_wrapper_58' in res, 'real receipt expected'
    return int(val(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}')),res
def collect(cid, amount):
    path=f'collections/account/{cid}'
    page=h.request(path);form=h.fdata(page,'customer-collection-form')
    form.update(amount=str(amount),channel='cash')
    result=h.post(path,form,page)
    h.check(bool(result),'collection completed')
    return result

sku = '2000000000060'
supplier_sku = '2000000000077'
label = 'POS56 Financial Fixture'
if mode == 'before':
    page=h.request('config');locale=h.fdata(page,'locale_config_form')
    locale.update(language='ar-EG:arabic',number_locale='en_US',currency_symbol='ر.ي',currency_code='YER',
                  timezone='Asia/Aden',dateformat='Y-m-d',timeformat='H:i:s',currency_decimals='0',
                  tax_decimals='2',quantity_decimals='0',cash_decimals='0',country_codes='YE',
                  payment_reference_code_min='3',payment_reference_code_max='40')
    locale.pop('date_or_time_format',None)
    h.json_ok(h.post('config/saveLocale',locale,page),'Arabic/YER lab locale')
    drawer_rows=db('SELECT id,name FROM T_pos_cash_drawers')
    if drawer_rows:
        assert windows and len(drawer_rows)==1 and drawer_rows[0][1]=='POS55 fixture drawer'
        drawer=int(drawer_rows[0][0])
        cash_action('configure',{'drawer_id':drawer,'name':label,'employee_id':1,'sale_default':'1','withdraw_default':'1'})
    else:
        assert not windows
        cash_action('configure',{'name':label,'employee_id':1,'sale_default':'1','withdraw_default':'1'})
        drawer=int(val('SELECT id FROM T_pos_cash_drawers'))
    loc=int(val('SELECT location_id FROM T_stock_locations WHERE deleted=0'))
    for code,name,qty,price,cost in [(sku,'صنف اختبار القبول',10,500,350),(supplier_sku,'صنف مورد اختبار',0,500,400)]:
        h.json_ok(h.post('items/save',{'name':name,'category':'POS56','item_number':code,'description':'',
          'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':1,'qty_per_pack':1,
          'unit_price':price,'cost_price':cost,'reorder_level':0,'pack_name':'piece',f'quantity_{loc}':qty},
          h.request('items')),'synthetic item')
    fields=dict.fromkeys(('discount','package_id','email','phone_number','address_1','address_2','city','state',
                          'zip','country','comments','tax_id','account_number','company_name','sales_tax_code_id'),'')
    fields.update(first_name='POS56',last_name='Financial Customer',date=f'{today} 09:00:00',employee_id=1)
    cid=int(h.json_ok(h.post('customers/save',fields,h.request('customers')),'synthetic customer')['id'])
    shift=open_shift(drawer,10000)
    cash,receipt=checkout(cid,sku,1,500,'pay')
    mixed,mixed_receipt=checkout(cid,sku,2,400,'credit')
    h.check(cash!=mixed and h.paid(cash)==500 and h.paid(mixed)==400 and stmt(cid)==600 and stock(sku)==7,
            'cash and mixed sales reconcile 500+400, debt 600, stock 7')
    collect(cid,200)
    assert stmt(cid)==400 and movement(shift,'cash')==1100
    category=int(h.json_ok(h.post('expenses_categories/save',{'category_name':'POS56 Fixture expense','category_description':'Synthetic'},
                                  h.request('expenses_categories/view')),'synthetic expense category')['id'])
    page=h.request('expenses/view');form=h.fdata(page,'expenses_edit_form')
    form.update(date=f'{today} 12:00:00',amount='100',tax_amount='0',description='POS56 fixture expense',
                employee_id='1',supplier_id='',supplier_tax_code='',expense_category_id=category,payment_type='نقدى')
    ex=int(h.json_ok(h.post('expenses/save',form,page),'cash expense')['id'])
    h.check(db(f"SELECT channel,amount FROM T_pos_cash_movements WHERE kind='expense' AND source_id={ex}")[0][0]=='cash'
            and movement(shift,'cash')==1000,'expense cash reconciliation')
    supplier_fields=dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country',
                                  'comments','gender','agency_name','category','account_number','tax_id'),'')
    supplier_fields.update(first_name='POS56',last_name='Supplier',company_name='POS56 Currency Fixture')
    sid=int(h.json_ok(h.post('suppliers/save',supplier_fields,h.request('suppliers')),'synthetic supplier')['id'])
    page=h.request('purchase-fx');rate=h.fdata(page,'purchase-fx-form')
    rate.update(currency='SAR',rate='413',source_reference='POS56 fixture FX')
    h.post('purchase-fx/record',rate,page)
    page=h.post('receivings/selectSupplier',{'supplier':sid},h.request('receivings'))
    page=h.post('receivings/add',{'item':supplier_sku},page)
    key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]
    line=re.search(r'name="purchase_unit_price\[(\d+)\]"',page)[1]
    body={'receiving_request_key':key,'purchase_currency':'SAR','purchase_invoice_reference':'POS56-SAR-10',
          'purchase_invoice_date':rate['effective_at'][:10],f'purchase_unit_price[{line}]':'10',
          f'purchase_discount[{line}]':'0',f'purchase_discount_type[{line}]':'fixed',f'purchase_charges[{line}]':'0'}
    purchase=h.post('receivings/complete',body,page)
    invoice=db("SELECT invoice_id,receiving_id,invoice_total,historical_yer_total FROM T_purchase_currency_invoices WHERE invoice_reference='POS56-SAR-10'")[0]
    iid=int(invoice[0])
    h.check([D(v) for v in invoice[2:]]==[D(10),D(4130)] and stock(supplier_sku)==1,'foreign receiving snapshot 10 SAR = 4130 YER; stock 1')
    purchase_summary=summary(purchase)
    h.check(h.money(purchase_summary['إجمالي الفاتورة بعملتها الأصلية'])==10 and h.money(purchase_summary['المكافئ التاريخي بالريال اليمني'])==4130,'purchase print model reconciles original currency and rate')
    path=f'supplier-payables/invoice/{iid}'
    page=h.request(path);form=h.fdata(page,'supplier-payment-form')
    form.update(invoice_amount='4',payment_amount='1800',payment_method='cash',payment_currency='YER',reference='POS56-CASH-4SAR')
    voucher=h.post(path+'/open',form,page)
    pay=db(f'SELECT invoice_amount,actual_yer_amount,historical_yer_amount FROM T_purchase_supplier_payments WHERE invoice_id={iid}')[0]
    h.check([D(v) for v in pay]==[D(4),D(1800),D(1652)] and '6.0000 SAR' in h.request(path),'supplier paid 4 SAR, 6 outstanding, realized rate difference 148 YER')
    h.check(movement(shift,'cash')==-800,'supplier payment debits same shift cash')
    close_shift(shift,9200)
    h.check(stmt(cid)==400 and stock(sku)==7 and stock(supplier_sku)==1 and h.sales_count()==baseline+2,'before update independent actual balances: debt 400, stock 7/1, cash 9200')
    print('PASS POS56 finance before update',flush=True)
else:
    assert h.sales_count()==baseline+2
    cid=int(val("SELECT c.person_id FROM T_customers c JOIN T_people p ON c.person_id=p.person_id WHERE p.first_name='POS56' AND p.last_name='Financial Customer'"))
    drawer=int(val("SELECT id FROM T_pos_cash_drawers WHERE name='POS56 Financial Fixture'"))
    shift=int(val(f'SELECT MAX(id) FROM T_pos_cash_shifts WHERE drawer_id={drawer}'))
    old_shift=db(f'SELECT expected_cash,counted_cash,closed_at FROM T_pos_cash_shifts WHERE id={shift}')
    h.check([D(v) for v in old_shift[0][:2]]==[D(9200),D(9200)] and stmt(cid)==400 and stock(sku)==7 and stock(supplier_sku)==1,'previous cash/debt/stock preserved')
    invoice=db("SELECT invoice_id,receiving_id,invoice_total,historical_yer_total FROM T_purchase_currency_invoices WHERE invoice_reference='POS56-SAR-10'")[0]
    iid=int(invoice[0])
    h.check([D(v) for v in invoice[2:]]==[D(10),D(4130)] and '6.0000 SAR' in h.request(f'supplier-payables/invoice/{iid}'),'supplier debt and historical FX preserved')
    mixed=int(val(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}'))
    original=db(f'SELECT * FROM T_sales WHERE sale_id={mixed}')
    next_shift=open_shift(drawer,1000)
    collect(cid,200);assert stmt(cid)==200
    page=h.post('sales/changeMode',{'mode':'return'},h.request('sales'))
    page=h.post('sales/add',{'item':f'POS {mixed}'},page)
    line=re.search(r'id="cart_(\d+)"',page)[1];edit=h.fdata(page,f'cart_{line}')
    edit.update(quantity='-1',discount_type=0,discounted_total='')
    page=h.post(f'sales/editItem/{line}',edit,page)
    form=h.fdata(page,'buttons_form')
    form.update(return_channel='cash',return_reference='',return_confirmed='1')
    if 'return_review' not in form: form['return_review']=re.search(r'name="return_review"[^>]*value="([^"]+)"',page)[1]
    h.post('sales/complete',form,page)
    ret=int(val(f'SELECT MAX(return_sale_id) FROM T_pos_linked_returns WHERE original_sale_id={mixed}'))
    refund=summary(h.request(f'sales/receipt/{ret}'))
    h.check(h.money(refund['تخفيض المديونية'])==200 and h.money(refund['النقد المسترد الموثق'])==300
            and stmt(cid)==0 and stock(sku)==8 and movement(next_shift,'cash')==-100,'linked return after collection clears debt 200, refunds 300 and restores stock')
    h.check(db(f'SELECT * FROM T_sales WHERE sale_id={mixed}')==original,'original invoice immutable')
    new,receipt=checkout(cid,sku,1,500,'pay')
    h.check(h.paid(new)==500 and stock(sku)==7 and stmt(cid)==0 and movement(next_shift,'cash')==400,'new sale after update and linked return')
    close_shift(next_shift,1400)
    h.check(db(f'SELECT expected_cash,counted_cash,closed_at FROM T_pos_cash_shifts WHERE id={shift}')==old_shift,'previous closed shift unchanged')
    statement=h.request(f'customers/statementPrint/{cid}?range=all&items=0')
    closing=re.search(r'id="closing-balance"><bdi>(.*?)</bdi>',statement,re.S)
    h.check(bool(closing) and h.money(closing[1])==0,'customer printed statement closing balance agrees with ledger')
    h.check('6.0000 SAR' in h.request(f'supplier-payables/invoice/{iid}'),'supplier statement remains readable; debt unchanged')
    print('PASS POS56 finance after update',flush=True)
