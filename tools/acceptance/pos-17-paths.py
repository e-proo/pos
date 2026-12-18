#!/usr/bin/env python3
"""POS-17 HTTP transfer, supplier return and native reversal; disposable DB only."""
from decimal import Decimal
from pathlib import Path
import re
from runpy import run_path

helpers = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, check, get, post, json_ok = (helpers[name] for name in ('db', 'check', 'request', 'post', 'json_ok'))
schema = helpers['schema']
check(re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema)
      and helpers['urlsplit'](helpers['base']).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[schema]], 'POS-17 exact loopback disposable schema')
check(db('SELECT COUNT(*) FROM T_receivings') == [['0']], 'POS-17 no preexisting transactions')
db("INSERT INTO T_stock_locations (location_name,deleted) VALUES ('POS17-Other',0);"
   "INSERT INTO T_permissions (permission_id,module_id,location_id)"
   " SELECT 'receivings_pos17_other','receivings',location_id FROM T_stock_locations WHERE location_name='POS17-Other';"
   "INSERT INTO T_permissions (permission_id,module_id,location_id)"
   " SELECT 'items_pos17_other','items',location_id FROM T_stock_locations WHERE location_name='POS17-Other';"
   "INSERT INTO T_grants (permission_id,person_id) VALUES ('receivings_pos17_other',1),('items_pos17_other',1);")
source = int(db("SELECT location_id FROM T_stock_locations WHERE location_name <> 'POS17-Other' AND deleted=0")[0][0])
other = int(db("SELECT location_id FROM T_stock_locations WHERE location_name='POS17-Other'")[0][0])

login = post('login', {'username':'admin','password':'pointofsale'}, get('login'))
check('login-form' not in login, 'POS-17 login')
supplier_link = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country','comments',
                               'gender','agency_name','category','account_number','tax_id'), '')
supplier_link.update(first_name='Stock', last_name='Supplier', company_name='POS17 Supplier')
supplier = int(json_ok(post('suppliers/save',supplier_link,get('suppliers')),'POS-17 synthetic supplier')['id'])
barcode = '2000000000015'
item = int(json_ok(post('items/save', {
    'name':'POS17 Path Fixture', 'category':'POS17', 'item_number':barcode, 'description':'',
    'tax_names[]':[''], 'tax_percents[]':[''], 'receiving_quantity':'30', 'qty_per_pack':'1',
    'unit_price':'200', 'cost_price':'150', 'reorder_level':'0', 'pack_name':'piece',
    f'quantity_{source}':'0', f'quantity_{other}':'0',
},get('items')),'POS-17 item with base units')['id'])

def quantity():
    return {int(loc): Decimal(balance) for loc,balance in db(
        f'SELECT location_id,quantity FROM T_item_quantities WHERE item_id={item} ORDER BY location_id')}

def movement(reference):
    return {int(loc): Decimal(delta) for loc,delta in db(
        f'SELECT trans_location, SUM(trans_inventory) FROM T_inventory '
        f"WHERE trans_comment='{reference}' AND trans_items={item} GROUP BY trans_location")}

def movement_count(reference):
    return int(db(f"SELECT COUNT(*) FROM T_inventory WHERE trans_comment='{reference}' AND trans_items={item}")[0][0])

def key_from(page):
    return re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]

def complete(route, expected_id, page):
    key = key_from(page)
    fields = {'receiving_request_key':key,'payment_type':'Cash'}
    first = post(route, fields, page)
    repeated = post(route,fields,first)
    receipt_id = db(f"SELECT receiving_id FROM T_receivings WHERE request_key='{key}'")[0][0]
    reference = f'RECV {receipt_id}'
    check(reference in first and reference in repeated
          and db(f"SELECT COUNT(*) FROM T_receivings WHERE request_key='{key}'") == [['1']],
          f'POS-17 completion/replay uses same {reference}')
    return reference

def add_line(page, units, price=150, discount=0):
    page = post('receivings/add',{'item':barcode},page)
    line = re.search(r'id="cart_(\d+)"',page)[1]
    return post(f'receivings/editItem/{line}', {
        'description':'','serialnumber':'','quantity':str(units),'price':str(price),'receiving_quantity':'1',
        'discount':str(discount),'discount_type':'0'
    },page)

page = post('receivings/changeMode',{'mode':'receive'},get('receivings'))
page = post('receivings/changeMode',{'mode':'receive','stock_source':source},page)
page = post('receivings/selectSupplier',{'supplier':supplier},page)
page = add_line(page,20)
wrong = post('receivings/requisitionComplete',{'receiving_request_key':key_from(page)},page)
check('RECV 1' not in wrong and db('SELECT COUNT(*) FROM T_receivings') == [['0']],
      'POS-17 standard intake cannot post through transfer-only completion')
intake = complete('receivings/complete',1,wrong)
check(quantity()=={source:20,other:0} and movement(intake)=={source:20} and movement_count(intake)==1,
      'POS-17 intake kept source 20 and other site unchanged', [quantity(), movement(intake), movement_count(intake)])

config = get('config')
config_fields = helpers['fdata'](config,'general_config_form')
config_fields['receiving_calculate_average_price'] = '1'
json_ok(post('config/saveGeneral',config_fields,config),'POS-17 fixture switched on supplier averaging')
page = post('receivings/changeMode',{'mode':'requisition'},get('receivings'))
page = post('receivings/changeMode',{'mode':'requisition','stock_source':source,'stock_destination':other},page)
page = add_line(page,5,price=175,discount=2)
wrong = post('receivings/complete',{'receiving_request_key':key_from(page)},page)
check('RECV 2' not in wrong and db('SELECT COUNT(*) FROM T_receivings') == [['1']] and quantity()=={source:20,other:0},
      'POS-17 transfer cannot be posted as a one-leg intake')
# Synthetic schema-only fault injection: fail the second (destination) line.
db(f'CREATE TRIGGER test_pos23_second_leg BEFORE INSERT ON T_receivings_items FOR EACH ROW '
   f'SET NEW.item_location = IF(NEW.item_location={other},NULL,NEW.item_location)')
try:
    failed = post('receivings/requisitionComplete', {'receiving_request_key':key_from(wrong)}, wrong)
    check('RECV 2' not in failed and quantity()=={source:20,other:0}
          and db('SELECT COUNT(*) FROM T_receivings')==[['1']],
          'POS-23 failed destination leg rolls back source, document, and movement')
finally:
    db('DROP TRIGGER test_pos23_second_leg')
transfer = complete('receivings/requisitionComplete',2,failed)
check(quantity()=={source:15,other:5} and movement(transfer)=={source:-5,other:5} and movement_count(transfer)==2,
      'POS-17 transfer was exactly two opposite legs, no additional stock', [quantity(), movement(transfer), movement_count(transfer)])
transfer_id = int(transfer.split()[1])
rows = db(f'SELECT line,receiving_quantity,item_unit_price,discount FROM T_receivings_items WHERE receiving_id={transfer_id} ORDER BY line')
check(len(rows)==2 and rows[0][0]!=rows[1][0]
      and all(tuple(map(Decimal,row[1:]))==(1,175,2) for row in rows),
      'POS-17 transfer retained chosen x1, price, discount and distinct leg lines', rows)
check(Decimal(db(f'SELECT cost_price FROM T_items WHERE item_id={item}')[0][0])==150,
      'POS-17 transfer did not recalculate average cost')

page = post('receivings/changeMode',{'mode':'return'},get('receivings'))
page = post('receivings/changeMode',{'mode':'return','stock_source':source},page)
page = post('receivings/selectSupplier',{'supplier':supplier},page)
returned = complete('receivings/complete',3,add_line(page,-2))
returned_id = int(returned.split()[1])
check(quantity()=={source:13,other:5} and movement(returned)=={source:-2} and movement_count(returned)==1
      and db(f'SELECT supplier_id FROM T_receivings WHERE receiving_id={returned_id}')==[[str(supplier)]],
      'POS-17 supplier return reduced original site by two once')

for i in range(2):
    result = json_ok(post(f'receivings/delete/{returned_id}',{'reason':'Acceptance correction'},get('receivings')),'POS-17 authorized native correction' if i==0 else 'POS-17 correction replay acknowledged')
check(quantity()=={source:15,other:5} and movement('RECV '+str(result['reversal_id']))=={source:2}
      and movement_count('RECV '+str(result['reversal_id']))==1 and db(f'SELECT receiving_id FROM T_receivings WHERE receiving_id={returned_id}')==[[str(returned_id)]],
      'POS-17 correction restored returned units once; original receipt remains')
