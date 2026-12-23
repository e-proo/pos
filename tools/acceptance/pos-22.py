#!/usr/bin/env python3
"""Costing HTTP acceptance; /tmp runner on a fresh, isolated synthetic database."""
from html import unescape
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from uuid import uuid4
import json
import re

base = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, check, get, post, json_ok = (base[n] for n in ('db','check','request','post','json_ok'))
schema = base['schema']
check(re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema)
      and base['urlsplit'](base['base']).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[schema]], 'POS-22 isolated loopback database')
check(db('SELECT COUNT(*) FROM T_sales') == [['0']], 'POS-22 empty test sales ledger')
page = post('login', {'username':'admin','password':'pointofsale'}, get('login'))
check('login-form' not in page, 'POS-22 owner session')
location = int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
supplier_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country',
                                 'comments','gender','agency_name','category','account_number','tax_id'), '')
supplier_fields.update(first_name='Cost',last_name='Supplier',company_name='POS22 Synthetic Supplier')
supplier = int(json_ok(post('suppliers/save',supplier_fields,get('suppliers')), 'POS-22 supplier')['id'])

def mk_item(barcode, name, cost='150', qty='0'):
    return int(json_ok(post('items/save', {
        'name':name,'category':'POS22','item_number':barcode,'description':'',
        'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'1','qty_per_pack':'1',
        'unit_price':'200','cost_price':cost,'reorder_level':'0','pack_name':'piece',
        f'quantity_{location}':qty,
    },get('items')), 'POS-22 item '+name)['id'])

def sell(barcode, count, customer_id=None):
    p = get('sales')
    if customer_id:
        p = post('sales/selectCustomer',{'customer':customer_id},p)
    for _ in range(count):
        p = post('sales/add',{'item':barcode},p)
    p = post('sales/addPayment',{'payment_type':'Cash','amount_tendered':str(count*200)},p)
    key = re.search(r'name="inventory_request_key" value="([a-f0-9]{32})"',p).group(1)
    done = post('sales/complete', {'inventory_request_key':key}, p)
    sale = int(db(f"SELECT sale_id FROM T_sales WHERE inventory_request_key='{key}'")[0][0])
    check(f'POS {sale}' in done, 'POS-22 synthetic sale completed')
    check(db(f'SELECT COUNT(*) FROM T_inventory_deficit_sales WHERE sale_id={sale}')==[['1']],
          'POS-22 original HTTP sale captured exactly one deficit')
    return sale, int(db(f'SELECT deficit_id FROM T_inventory_deficit_sales WHERE sale_id={sale}')[0][0])

def post_json(route, fields, page=None):
    try:
        return json.loads(post(route,fields,page))
    except HTTPError as error:
        raise AssertionError((route,error.code,error.read().decode('utf-8')[:500])) from error

def quick(item, units, reference):
    page = get('quick_receipts')
    now = unescape(re.search(r'name="effective_at" value="([^"]+)"',page).group(1))
    fields = dict(supplier_id=supplier,item_id=item,location_id=location,receiving_reference=reference,
                  units_received=str(units),effective_at=now)
    rid = post_json('quick_receipts/draft?format=json',fields,page)['id']
    check(post_json(f'quick_receipts/authorise/{rid}?format=json',{})['id']==rid, 'POS-22 authorised quick intake')
    return rid

def invoice(receipt, suffix, quantity, price):
    page = get(f'quick_receipts/view/{receipt}')
    today = unescape(re.search(r'name="invoice_date" type="date" value="([^"]+)"',page).group(1))
    fields=dict(invoice_reference='POS22-INVOICE-'+suffix,invoice_date=today,base_quantity=str(quantity),net_unit_price=price)
    check(post_json(f'quick_receipts/invoice/{receipt}?format=json',fields)['id']==receipt,
          'POS-22 immutable source allocated in POS21 '+suffix)
    return int(db(f"SELECT l.invoice_line_id FROM T_quick_receipt_invoice_lines l JOIN T_quick_receipt_invoices i ON i.invoice_id=l.invoice_id WHERE i.invoice_reference='POS22-INVOICE-{suffix}'")[0][0])

def attempt(route, fields, status):
    try:
        out=post(route,fields)
        check(status==200,'POS-22 expected success on '+route)
        return out
    except HTTPError as e:
        check(e.code==status,'POS-22 expected blocked response '+str(status),(e.code,e.read().decode('utf-8')[:160]))
        return None

def snapshot():
    return db('CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_customer_receivables,T_customer_collection_receipts,T_inventory,T_item_quantities,T_items')

barcode = '2000000000015'
item = mk_item(barcode,'POS22 Milk',qty='2')
sale, deficit = sell(barcode,5)
check(db(f'SELECT base_quantity,saved_unit_cost FROM T_inventory_deficit_sales WHERE deficit_id={deficit}')==[['3.000','150.0000']],
      'POS-22 capture only 3 uncovered of 5 sold')
unknown_item=mk_item('2000000000022','POS22 Unknown','0')
unknown_sale, unknown_deficit = sell('2000000000022',1)
check(db(f'SELECT saved_unit_cost IS NULL FROM T_inventory_deficit_sales WHERE deficit_id={unknown_deficit}')==[['1']],
      'POS-22 zero historical cost not misrepresented as known')
A=quick(item,10,'COST-RECEIPT-A')
L1=invoice(A,'A','2','180.0001')
L2=invoice(A,'B','1','120.0000')
B=quick(unknown_item,1,'COST-RECEIPT-B')
L3=invoice(B,'C','1','100.0000')
p=get('inventorycosting')
check('POS22 Milk' in p and 'POS22 Unknown' in p and 'POS22-INVOICE-A' in p,'POS-22 owner report displays original evidence and invoice sources')
before=snapshot()

def settle(d,l,q,status=200,key=None,reason='Explicit source match'):
    return attempt('inventorycosting/settle',{'location':location,'deficit_id':d,'invoice_line_id':l,
        'quantity':q,'reason':reason,'request_key':key or uuid4().hex,'posting_date':'2000-01-01'},status)

settle(unknown_deficit,L3,'1',409)
settle(deficit,L3,'1',409)
K=uuid4().hex
settle(deficit,L1,'1.250',key=K)
settle(deficit,L1,'1.250',key=K)
store_today = unescape(re.search(r'id="cost-through" name="through" value="([^"]+)"',p).group(1))
posted = db('SELECT base_quantity,cost_delta,posting_date FROM T_inventory_cost_entries')
check(posted==[['1.250','37.5001250',store_today]],
      'POS-22 exact amount, stable replay, and client dating ignored', posted)
settle(deficit,L1,'1.200',409,key=K)
settle(deficit,L1,'0.751',409)
settle(deficit,L1,'0.750')
settle(deficit,L2,'1')
check(db('SELECT SUM(base_quantity),SUM(cost_delta) FROM T_inventory_cost_entries')==[['3.000','30.0002000']],
      'POS-22 full explicit allocations at different unit costs')
settle(deficit,L2,'0.001',409)
check(snapshot()==before,'POS-22 costing did not change sales, debt, payments, stock or catalog')
invoice_reversal=f'quick_receipts/reverseInvoice/{A}/{L1}?format=json'
attempt(invoice_reversal,{'credit_reference':'POS22 CREDIT A','reason':'Cost compensation required'},409)

def reverse(entry,status=200,key=None):
    return attempt('inventorycosting/reverse',{'location':location,'entry_id':entry,
        'reason':'Reverse cost only','request_key':key or uuid4().hex},status)

r=uuid4().hex
reverse(1,key=r)
reverse(1,key=r)
reverse(1,409)
reverse(2)
before_invoice_reverse=snapshot()
attempt(invoice_reversal,{'credit_reference':'POS22 CREDIT A','reason':'Original invoice correction'},200)
check(snapshot()==before_invoice_reverse,'POS-22 compensated invoice can be reversed without stock or sale mutation')
settle(deficit,L1,'0.100',404)
today=store_today
p=get(f'inventorycosting?location={location}&from={today}&through={today}')
check('-30.0000000' in p and 'cost-entry-4' in p and 'cost-entry-5' in p,
      'POS-22 independent current-period report shows signed adjustments and reversals')
check(db('SELECT SUM(base_quantity),SUM(cost_delta),COUNT(*) FROM T_inventory_cost_entries')==[['1.000','-30.0000000','5']],
      'POS-22 reversal is append-only, once per approved original')
try:
    get('inventorycosting?location=99999999')
    raise AssertionError('ungranted site was not denied')
except HTTPError as e:
    check(e.code==403,'POS-22 report refuses an ungranted location')

L4=invoice(A,'D','1','200.0000')
settle(deficit,L4,'0.500')
C=mk_item('2000000000039','POS22 Refund test','150')
sale_returned,D2=sell('2000000000039',2)
R3=quick(C,2,'COST-RECEIPT-RETURN')
L5=invoice(R3,'E','2','200.0000')
settle(D2,L5,'1')
p=post('sales/changeMode',{'mode':'return'},get('sales'))
p=post('sales/add',{'item':f'POS {sale_returned}'},p)
line=re.search(r'id="cart_(\d+)"',p).group(1)
fields=base['fdata'](p,f'cart_{line}')
fields.update(quantity='-1',discount_type=0,discounted_total='')
p=post(f'sales/editItem/{line}',fields,p)
post('sales/complete',dict(base['fdata'](p,'buttons_form'),return_channel='cash',return_confirmed='1',return_reference=''),p)
check(db(f'SELECT COUNT(*) FROM T_pos_linked_returns WHERE original_sale_id={sale_returned}')==[['1']],
      'POS-22 authorised customer return is recorded through linked sale flow')
check('Linked customer return:' in get('inventorycosting'),
      'POS-22 existing settlement on a later-returned line is flagged for review')
settle(D2,L5,'1',409)
return_entry=int(db(f'SELECT entry_id FROM T_inventory_cost_entries WHERE deficit_id={D2}')[0][0])
before_storno=snapshot()
reverse(return_entry)
check(snapshot()==before_storno,'POS-22 correcting cost after linked return leaves sale/refund/stock intact')
print('POS-22 runtime acceptance complete',flush=True)
