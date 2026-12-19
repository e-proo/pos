#!/usr/bin/env python3
"""Owner item-card cost setup via authenticated HTTP on a fresh disposable local MariaDB."""
import json
import re
from decimal import Decimal
from pathlib import Path
from runpy import run_path

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, get, post, check, json_ok, form = (h[k] for k in ('db', 'request', 'post', 'check', 'json_ok', 'fdata'))
schema = h['schema']
assert re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema)
assert h['urlsplit'](h['base']).hostname in ('127.0.0.1', 'localhost')
assert db('SELECT DATABASE()') == [[schema]]
assert db('SELECT (SELECT COUNT(*) FROM T_items),(SELECT COUNT(*) FROM T_fx_retail_sources)') == [['0','0']]

auth = dict(username='admin', password='pointofsale')
post('login', auth, get('login'))
page = get('config')
locale = form(page, 'locale_config_form')
locale.update(language='ar-EG:arabic', number_locale='en_US', currency_symbol='ر.ي', currency_code='YER',
              timezone='Asia/Aden', dateformat='Y-m-d', timeformat='H:i:s', currency_decimals='0',
              tax_decimals='2', quantity_decimals='0', cash_decimals='0', country_codes='YE',
              payment_reference_code_min='3', payment_reference_code_max='40')
locale.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', locale, page), 'Arabic YER locale')
loc = int(db('SELECT MIN(location_id) FROM T_stock_locations WHERE deleted = 0')[0][0])

def save(item=None, **overrides):
    fields = {'name': 'FX Cart Product', 'category': 'Acceptance', 'description': '',
              'tax_names[]': [''], 'tax_percents[]': [''], 'cost_price': '150', 'unit_price': '200',
              'qty_per_pack': '1', 'pack_name': 'piece', 'reorder_level': '0', 'receiving_quantity': '1'}
    if item is None:
        fields[f'quantity_{loc}'] = '20'
    fields.update(overrides)
    path = f'items/save/{item}' if item else 'items/save'
    return post(path, fields, get(f'items/view/{item}' if item else 'items/view'))

def get_source(item):
    return db(f'''SELECT currency_code,source_cost,margin_target,margin_kind,revision,source_unit_qty
                  FROM T_fx_retail_sources WHERE item_id={int(item)}''')

def get_item(item):
    return db(f'SELECT name,cost_price,unit_price FROM T_items WHERE item_id={int(item)}')

def rate(currency, value, ref):
    page = get('purchase-fx')
    fields = form(page, 'purchase-fx-form')
    fields.update(currency=currency, rate=value, source_reference=ref)
    return post('purchase-fx/record', fields, page)

page = get('items/view')
check('fx_card_cost' in page and 'تكلفة إعادة الشراء بعملة أجنبية' in page,
      'new item form includes localized optional foreign cost')
local = int(json_ok(save(name='Local only'), 'standard item without FX saved')['id'])
check(get_source(local) == [], 'blank cost leaves local item outside repricing')
check(not json.loads(save(name='Wrong currency', fx_card_cost='1', fx_card_currency='YER', fx_card_revision='0'))['success'],
      'local currency rejected in foreign cost input')
check(db("SELECT COUNT(*) FROM T_items WHERE name='Wrong currency'") == [['0']], 'invalid setup writes no item')
first = int(json_ok(save(fx_card_cost='٠٫٤', fx_card_currency='SAR', fx_card_revision='0'),
                    'owner saves replacement cost with Arabic digits')['id'])
check(get_source(first) == [['SAR','0.40000000','50.00000000','fixed','1','1.000']], 'source and fixed 50 margin saved')
check(list(map(Decimal, get_item(first)[0][1:])) == [Decimal(150), Decimal(200)], 'base catalog cost and selling price not altered by FX setup')
check('value="0.4"' in get(f'items/view/{first}'), 'saved foreign cost appears on reopened item card')
check('data-rate-sar=""' in get(f'items/view/{first}'), 'source can wait for first rate')
post('fx-retail/settings', {'step': '10', 'enabled': '1'}, get('fx-retail'))
check('CARD-SAR-450' in rate('SAR', '450', 'CARD-SAR-450'), 'recorded SAR quote')
check('230 YER' in get('fx-retail?currency=SAR') and Decimal(get_item(first)[0][2]) == Decimal(200),
      'queue proposes 230 without publishing retail price')
json_ok(save(first, name='FX Cart Renamed', fx_card_cost='0.4', fx_card_currency='SAR', fx_card_revision='1'),
        'normal edit with unchanged source')
check(get_source(first)[0][4] == '1', 'unchanged source does not churn revision or margin')
json_ok(save(first, name='FX Cart Renamed', fx_card_cost='0.5', fx_card_currency='USD', fx_card_revision='1'),
        'owner changes card-managed cost and currency')
check(get_source(first) == [['USD','0.50000000','50.00000000','fixed','2','1.000']], 'updated source uses original pricing queue')
check(not json.loads(save(first, name='STALE SHOULD ROLLBACK', fx_card_cost='0.6', fx_card_currency='USD',
                          fx_card_revision='1'))['success'], 'stale card source rejected')
check(get_item(first)[0][0] == 'FX Cart Renamed' and get_source(first)[0][4] == '2', 'stale save rolls back all item writes')
packed = int(json_ok(save(name='Pack below cost', qty_per_pack='3', fx_card_cost='2',
                         fx_card_currency='USD', fx_card_revision='0'), 'packed item setup')['id'])
check(get_source(packed) == [['USD','2.00000000','0.00000000','fixed','1','3.000']],
      'selling pack is used when calculating margin and below-cost margin floors at zero')
post('fx-retail/source', {'item_id': local, 'currency': 'SAR', 'cost': '1.5', 'reference': 'Supplier quote',
                         'kind': 'fixed', 'margin': '40'}, get('fx-retail'))
protected = get_source(local)
check('name="fx_card_cost"' not in get(f'items/view/{local}') and protected[0][2] == '40.00000000',
      'owner sees existing non-card source without an overriding input')
check(not json.loads(save(local, name='OVERRIDE SHOULD ROLLBACK', fx_card_cost='1',
                          fx_card_currency='USD', fx_card_revision='1'))['success'],
      'request cannot override an existing external source')
check(get_source(local) == protected and get_item(local)[0][0] == 'Local only', 'external source and item stay unchanged')

db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES ('POS','FX clerk','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'fx-card-clerk',password,(SELECT MAX(person_id) FROM T_people),0,hash_version FROM T_employees WHERE person_id=1;"
   "INSERT INTO T_grants(permission_id,person_id,menu_group)"
   " SELECT g.permission_id,e.person_id,g.menu_group FROM T_grants g JOIN T_employees e ON e.username='fx-card-clerk'"
   " WHERE g.person_id=1 AND g.permission_id IN ('items','items_stock');")
h['cookie'].clear()
post('login', dict(username='fx-card-clerk', password='pointofsale'), get('login'))
check('name="fx_card_cost"' not in get('items/view'), 'items clerk never sees the setup')
check(not json.loads(save(name='Clerk FX', fx_card_cost='2', fx_card_currency='USD', fx_card_revision='0'))['success'],
      'forged FX fields on clerk save rejected')
check(db("SELECT COUNT(*) FROM T_items WHERE name='Clerk FX'") == [['0']], 'unauthorized save has no effects')
