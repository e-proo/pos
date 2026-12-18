#!/usr/bin/env python3
"""POS-32 purchase currency posting via authenticated HTTP; isolated MariaDB only."""
import json
import re
from pathlib import Path
from html import unescape
from runpy import run_path
from urllib.error import HTTPError

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, get, post, check, json_ok, fdata = (h[k] for k in ('db','request','post','check','json_ok','fdata'))
assert re.fullmatch(r'pos\w*acceptance\w*',h['schema']) and h['urlsplit'](h['base']).hostname=='127.0.0.1'
assert db('SELECT DATABASE()') == [[h['schema']]]
assert db('SELECT COUNT(*) FROM T_purchase_currency_invoices') == [['0']]
auth = {'username':'admin','password':'pointofsale'}
post('login', auth, get('login'))
locale = fdata(get('config'), 'locale_config_form')
locale.update(language='ar-EG:arabic', number_locale='en_US', currency_symbol='ر.ي', currency_code='YER',
              timezone='Asia/Aden', dateformat='Y-m-d', timeformat='H:i:s', currency_decimals='0',
              tax_decimals='2', quantity_decimals='0', cash_decimals='0', country_codes='YE',
              payment_reference_code_min='3', payment_reference_code_max='40')
locale.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', locale, get('config')), 'POS-32 locale fixture')
supplier_fields = dict.fromkeys(('email', 'phone_number', 'address_1', 'address_2', 'city', 'state',
                                 'zip', 'country', 'comments', 'gender', 'agency_name', 'category',
                                 'account_number', 'tax_id'), '')
supplier_fields.update(first_name='POS32', last_name='Supplier', company_name='POS32 Currency Supplier')
supplier = int(json_ok(post('suppliers/save', supplier_fields, get('suppliers')), 'POS-32 supplier fixture')['id'])
location = int(db('SELECT MIN(location_id) FROM T_stock_locations WHERE deleted=0')[0][0])
def create_item(barcode, name, factor):
    return int(json_ok(post('items/save', {
        'name':name, 'category':'POS32', 'item_number':barcode, 'description':'',
        'tax_names[]':[''], 'tax_percents[]':[''], 'qty_per_pack':'1', 'receiving_quantity':factor,
        'unit_price':'200', 'cost_price':'100', 'reorder_level':'0', 'pack_name':'piece',
        f'quantity_{location}':'0',
    }, get('items')), 'POS-32 item fixture')['id'])
stock = create_item('2000000000015','POS32 Currency stock','1')
packed = create_item('2000000000022','POS32 Packed stock','12')
def fx(currency, rate, reference, minute=None):
    page = get('purchase-fx')
    fields = fdata(page,'purchase-fx-form')
    if minute is not None:
        fields['effective_at'] = minute
    fields.update(currency=currency,rate=rate,source_reference=reference)
    post('purchase-fx/record', fields, page)
    return fields['effective_at']
stamp = fx('SAR','413','POS32-SAR-original')
day = stamp[:10]
def native(ref, currency, barcode, unit, discount='0', dtype='fixed', charges='0'):
    page = post('receivings/selectSupplier', {'supplier':supplier}, get('receivings'))
    page = post('receivings/add', {'item':barcode}, page)
    check('purchase-invoice-fields' in page and 'فاتورة المورد بالعملة الأصلية' in page, 'POS-32 Arabic invoice panel')
    key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]
    line = re.search(r'name="purchase_unit_price\[(\d+)\]"',page)[1]
    fields = {'receiving_request_key':key, 'purchase_currency':currency,
              'purchase_invoice_reference':ref, 'purchase_invoice_date':day,
              f'purchase_unit_price[{line}]': unit, f'purchase_discount[{line}]': discount,
              f'purchase_discount_type[{line}]': dtype, f'purchase_charges[{line}]': charges}
    return page, fields
def quantity(item):
    return db(f'SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id={location}')[0][0]
def invoice(ref):
    return db(f"SELECT invoice_id,status,currency_code,invoice_total,historical_yer_total,yer_per_unit,COALESCE(receiving_id,0) "
              f"FROM T_purchase_currency_invoices WHERE invoice_reference='{ref}'")[0]
def expect(code, fn, label, key=None):
    try:
        fn()
    except HTTPError as exc:
        diagnostic = exc.read().decode()
        check(exc.code == code and (key is None or json.loads(diagnostic)['error'] == key), label, (exc.code, diagnostic[:200]))
    else:
        raise AssertionError(label)
p, body = native('POS32-MISSING', 'USD', '2000000000015', '1')
expect(422, lambda:post('receivings/complete',body,p),'POS-32 missing FX blocks standard intake')
check(quantity(stock)=='0.000' and db('SELECT COUNT(*) FROM T_receivings')==[['0']], 'POS-32 missing FX leaves stock and receipts untouched')
post('receivings/cancelReceiving', {}, p)

p, body = native('POS32-ACCEPT-100-SAR', 'SAR', '2000000000015', '١٠٠')
receipt = post('receivings/complete', body, p)
original=invoice('POS32-ACCEPT-100-SAR')
check(original[1:6]==['posted','SAR','100.0000','41300.0000','413.00000000'] and quantity(stock)=='1.000',
      'POS-32 standard intake posts exactly 1 unit and one historical rate snapshot')
check('purchase-invoice-snapshot' in receipt and '100.0000 SAR' in receipt and '41300.0000 YER' in receipt, 'POS-32 Arabic print includes both currencies')
post('receivings/complete', body, receipt)
check(quantity(stock)=='1.000' and db('SELECT COUNT(*) FROM T_receivings')==[['1']], 'POS-32 standard request replay commits once')
changed = dict(body)
unit_key = next(k for k in body if k.startswith('purchase_unit_price['))
changed[unit_key] = '101'
expect(409, lambda:post('receivings/complete',changed,receipt),'POS-32 same-key altered price denied')
p, duplicate = native('POS32-ACCEPT-100-SAR','SAR','2000000000015','100')
expect(409,lambda:post('receivings/complete',duplicate,p),'POS-32 duplicate supplier reference rolls back new stock receipt')
check(quantity(stock)=='1.000' and db('SELECT COUNT(*) FROM T_receivings')==[['1']]
      and db("SELECT COUNT(*) FROM T_inventory WHERE trans_comment LIKE 'RECV %'")==[['1']],
      'POS-32 duplicate did not add receipt, stock, or inventory movement')
post('receivings/cancelReceiving',{},p)

fx('USD','1300','POS32-USD-original')
p, usd = native('POS32-USD','USD','2000000000022','3','10','rate','0.8')
post('receivings/complete',usd,p)
usd_invoice = invoice('POS32-USD')
check(usd_invoice[3:6]==['33.2000','43160.0000','1300.00000000'] and quantity(packed)=='12.000',
      'POS-32 USD pack, percentage discount and charges reconcile exactly')
p, yer = native('POS32-YER','YER','2000000000015','150','5','fixed','0')
post('receivings/complete',yer,p)
yer_invoice=invoice('POS32-YER')
check(yer_invoice[3:6]==['145.0000','145.0000','1.00000000'],'POS-32 YER invoice uses fixed rate without a quote')
rev=json_ok(post('receivings/delete/'+yer_invoice[-1],{'reason':'Synthetic owner invoice void'},get('receivings')),
            'POS-32 ordinary confirmed reversal')
repeat=json_ok(post('receivings/delete/'+yer_invoice[-1],{'reason':'Synthetic owner invoice void'},get('receivings')),
               'POS-32 ordinary reversal exact replay')
check(rev['reversal_id']==repeat['reversal_id'] and invoice('POS32-YER')[1]=='void' and quantity(stock)=='1.000',
      'POS-32 ordinary reversal keeps original invoice and exactly compensates stock')

def qsend(path, fields=None):
    return json.loads(post('quick_receipts/'+path+'?format=json',fields or {},get('quick_receipts')))
def quick(ref):
    page=get('quick_receipts')
    arrival=unescape(re.search(r'name="effective_at" value="([^"]+)"',page)[1])
    ident=qsend('draft',{'supplier_id':supplier,'item_id':stock,'location_id':location,'receiving_reference':ref,
                          'units_received':'2','effective_at':arrival})['id']
    qsend('authorise/'+str(ident))
    return ident

first,second=quick('POS32-Q-1'),quick('POS32-Q-2')
stock_after=quantity(stock)
iq={'invoice_reference':'POS32-Q-SAR','invoice_date':day,'base_quantity':'2','net_unit_price':'20',
    'purchase_currency':'SAR','purchase_invoice_total':'100','purchase_charges':'0'}
expect(409,lambda:qsend(f'invoice/{first}',iq|{'invoice_reference':'POS32-ACCEPT-100-SAR'}),
       'POS-32 rejects the same invoice across native and quick intake','reference_conflict')
qsend(f'invoice/{first}',iq)
qsend(f'invoice/{first}',iq)
initial=invoice('POS32-Q-SAR')
check(initial[1]=='draft' and initial[3:6]==['100.0000','41300.0000','413.00000000'],
      'POS-32 partial quick allocation pins quote and leaves invoice in draft')
fx('SAR','450','POS32-SAR-changed',stamp)
expect(422,lambda:qsend(f'invoice/{second}',iq|{'net_unit_price':'31'}),'POS-32 allocation cannot exceed invoice total','invoice_amount_exceeds')
qsend(f'invoice/{second}',iq|{'net_unit_price':'30'})
reconciled=invoice('POS32-Q-SAR')
check(reconciled[1]=='posted' and reconciled[3:6]==initial[3:6] and quantity(stock)==stock_after,
      'POS-32 second quick allocation posts reconciled invoice, uses pinned 413, and does not restock')
check(invoice('POS32-ACCEPT-100-SAR')==original
      and '41300.0000 YER' in get('receivings/receipt/'+original[-1]),
      'POS-32 later FX update does not alter posted invoice or reprinted receipt')
link=json.loads(get(f'quick_receipts/view/{first}?format=json'))['invoice_lines'][0]
action=f'reverseInvoice/{first}/{link["invoice_line_id"]}'
credit={'reason':'Supplier voided and credited this entire invoice','credit_reference':'POS32-CR-01'}
expect(409,lambda:qsend(action,credit),'POS-32 posted multi-allocation cannot silently cancel one line','invoice_full_void_required')
qsend(action,credit|{'full_purchase_invoice':'1'})
qsend(action,credit|{'full_purchase_invoice':'1'})
check(invoice('POS32-Q-SAR')[1]=='void' and quantity(stock)==stock_after
      and db('SELECT COUNT(*) FROM T_quick_invoice_line_reversals')==[['2']],
      'POS-32 full quick invoice void retains both credits, leaves stock, and is idempotent')
assert db('SELECT COUNT(*) FROM T_sales')==[['0']]
print('POS32_CHAIN_INVOICE='+json.dumps({'id':int(original[0]), 'supplier_id':supplier, 'item_id':stock,
      'location_id':location, 'receipt_id':int(original[-1]), 'reference':'POS32-ACCEPT-100-SAR',
      'total':'100.0000', 'historical_yer_total':'41300.0000'},sort_keys=True))
