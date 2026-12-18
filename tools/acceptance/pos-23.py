#!/usr/bin/env python3
"""POS-23 controlled stock, reversal, historical cutoff: disposable HTTP/MariaDB."""
import json
import re
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, get, post, check, json_ok = (h[name] for name in ('db','request','post','check','json_ok'))
check(re.fullmatch(r'pos\w*acceptance\w*',h['schema']) and h['urlsplit'](h['base']).hostname=='127.0.0.1'
      and db('SELECT DATABASE()')==[[h['schema']]],'POS-23 isolated loopback DB')
post('login', {'username':'admin','password':'pointofsale'},get('login'))
config_page = get('config')
locale = h['fdata'](config_page, 'locale_config_form')
locale.update(timezone='Asia/Aden',dateformat='Y-m-d',timeformat='H:i:s')
locale.pop('date_or_time_format',None)
json_ok(post('config/saveLocale',locale,config_page),'POS-23 fixes shop clock to Asia/Aden')

loc = int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
item = int(json_ok(post('items/save',{
    'name':'POS23 Fixture','category':'POS23','item_number':'2000000000015','description':'',
    'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'1','qty_per_pack':'1',
    'unit_price':'200','cost_price':'150','reorder_level':'0','pack_name':'piece',f'quantity_{loc}':'0',
}, get('items')), 'POS-23 item fixture')['id'])
hand = lambda: db(f'SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id={loc}')[0][0]
page = get('receivings/stockControl')
check('stockWindow' in page, 'POS-23 owner can open stock controls')
last_day=(h['dt'].datetime.now(h['ZoneInfo']('Asia/Aden')).date()-h['dt'].timedelta(days=1)).isoformat()
def expect(code, fn, label):
    try:
        fn()
    except HTTPError as error:
        check(error.code == code,label,error.code)
        return
    raise AssertionError(label)
def put_window(kind,date,reason='owner fixture'):
    return post('receivings/stockWindow',{'kind':kind,'effective_date':date,'reason':reason},get('receivings/stockControl'))
def receipt_form():
    p=post('receivings/add',{'item':'2000000000015'},get('receivings'))
    key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',p)[1]
    return p,{'receiving_request_key':key,'payment_type':'Cash','effective_date':last_day,'historical_reason':'Late receiving fixture'}
p,d=receipt_form()
out=post('receivings/complete',d,p)
check('RECV 1' not in out and hand()=='0.000','POS-23 historical receiving default closed')
json_ok(put_window('open',last_day),'POS-23 owner explicitly opens bounded earlier date')
out=post('receivings/complete',d,out)
check('RECV 1' in out and last_day in out and hand()=='1.000','POS-23 historical intake commits with effective date')
check('RECV 1' in post('receivings/complete',d,out) and hand()=='1.000','POS-23 historical receipt replay unchanged')
check(db('SELECT effective_date,control_reason,DATE(receiving_time)>effective_date FROM T_receivings')==[[last_day,'Late receiving fixture','1']],
      'POS-23 recorded and effective dates differ and reason persisted')
ledger=json.loads(get(f'receivings/stockAsOf?item_id={item}&location_id={loc}&as_of={last_day}'))
check(str(ledger['ledger_balance'])=='1.000' and ledger['reconciled_current'] and
      ledger['recent_movements'][0]['effective_date']==last_day and not ledger['recent_movements'][0]['recorded_at'].startswith(last_day),
      'POS-23 historical as-of ledger and recorded timestamp reconcile')
json_ok(put_window('close',last_day),'POS-23 owner closes the date')
expect(409,lambda:put_window('open',last_day),'POS-23 closed date cannot reopen')
p,d=receipt_form()
out=post('receivings/complete',d,p)
check('RECV 2' not in out and hand()=='1.000','POS-23 historical receipt on closed date fails without write')
post('receivings/cancelReceiving',{},get('receivings'))
# Count 3 actual units today; replaying the same payload never adds 3 again.
p=get(f'items/inventory/{item}')
key=re.search(r'name="inventory_count_key" value="([a-f0-9]{32})"',p)[1]
count = {'inventory_count_key':key,'counted_quantity':'3.125','expected_quantity':'1.000','trans_comment':'Signed count fixture','stock_location':loc}
json_ok(post(f'items/saveInventory/{item}',count,p),'POS-23 controlled count posted')
json_ok(post(f'items/saveInventory/{item}',count,p),'POS-23 controlled count replay')
check(hand()=='3.125' and db("SELECT COUNT(*) FROM T_inventory_control_events WHERE kind='count'")==[['1']],
      'POS-23 count records difference once')
expect(409,lambda:post(f'items/saveInventory/{item}',{**count,'counted_quantity':'4'},p),'POS-23 changed count under same key rejected')
expect(403,lambda:post(f'items/saveInventory/{item}',{**count,'stock_location':999999},p),'POS-23 count denies forbidden location')
expect(422,lambda:post('receivings/delete/1',{},get('receivings')),'POS-23 reversal reason required')
fields={'reason':'Approved fixture reversal'}
rev=json_ok(post('receivings/delete/1',fields,get('receivings')),'POS-23 approved reversal')
rep=json_ok(post('receivings/delete/1',fields,get('receivings')),'POS-23 reversal replay')
check(rev['reversal_id']==rep['reversal_id'] and hand()=='2.125' and
      db('SELECT COUNT(*) FROM T_receivings')==[['2']] and
      db('SELECT COUNT(*) FROM T_receivings WHERE reverses_receiving_id=1')==[['1']],
      'POS-23 source and correction retained, one exact opposite movement')
expect(409,lambda:post('receivings/delete/1', {'reason':'Changed reason'},get('receivings')),'POS-23 conflicting reversal rejected')
print('POS-23 controlled stock acceptance complete')
