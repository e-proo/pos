#!/usr/bin/env python3
"""End-to-end inventory expansion acceptance. Run only with an isolated empty POS DB."""
from datetime import datetime, timedelta
from decimal import Decimal
from html import unescape
import json
import os
from pathlib import Path
import re
from runpy import run_path
from urllib.error import HTTPError

HERE = Path(__file__).resolve().parent
phase2 = run_path(str(HERE / 'pos-phase2.py'))
db, check, request, post, json_ok, fdata = (phase2[k] for k in (
    'db','check','request','post','json_ok','fdata'))
base, schema, split = (phase2[k] for k in ('base','schema','urlsplit'))
cash = phase2['cash']

def sql_num(query):
    return int(db(query)[0][0])

def sql_dec(query):
    return Decimal(db(query)[0][0])

def body(path, data=None, review=None, client=None):
    get, submit = request, post
    if client:
        get, submit = client['request'], client['post']
    path += ('&' if '?' in path else '?') + 'format=json'
    try:
        content = get(path) if data is None else submit(path,data,get(review) if review else None)
    except HTTPError as exc:
        exc.add_note(f'{path}: {exc.read().decode("utf-8",errors="replace")[:400]}')
        raise
    try:
        obj = json.loads(content)
    except json.JSONDecodeError as exc:
        raise AssertionError(f'{path}: expected JSON, got {content[:180]!r}') from exc
    if isinstance(obj, dict) and obj.get('success') is False:
        raise AssertionError(f'{path}: request failed: {obj!r}')
    return obj

def expect_denied(fn, name, accepted=(403,409,422)):
    try:
        fn()
    except HTTPError as exc:
        check(exc.code in accepted, name, exc.code)
        return
    raise AssertionError(f'{name}: accepted request that should have failed')

def fixture():
    check(split(base).scheme == 'http' and split(base).hostname in ('127.0.0.1', 'localhost') and
          re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema) and db('SELECT DATABASE()')==[[schema]],
          'POS-24 explicit synthetic DB and loopback')
    phase2['go']()
    run_path(str(HERE/'pos-phase1-barcode.py'))
    config = request('config')
    locale = fdata(config, 'locale_config_form')
    locale.update(language='ar-EG:arabic', number_locale='en_US', timezone='Asia/Aden',
                  quantity_decimals='3', currency_decimals='2', cash_decimals='2')
    locale.pop('date_or_time_format', None)
    json_ok(post('config/saveLocale', locale, config), 'POS-24 enable three quantity decimals')
    old_source = sql_num('SELECT location_id FROM T_stock_locations WHERE deleted=0')
    db("INSERT INTO T_stock_locations(location_name,deleted) VALUES ('POS24 Other',0)")
    other = sql_num("SELECT location_id FROM T_stock_locations WHERE location_name='POS24 Other'")
    for module in ('items','sales','receivings'):
        perm = f'{module}_pos24other'
        db(f"INSERT INTO T_permissions(permission_id,module_id,location_id) VALUES ('{perm}','{module}',{other});"
           f"INSERT INTO T_grants(permission_id,person_id) VALUES ('{perm}',1)")
    supplier_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country','comments',
        'gender','agency_name','category','account_number','tax_id'),'')
    supplier_fields.update(first_name='POS24', last_name='Supplier', company_name='POS24 Fixture Supplier')
    supplier = int(json_ok(post('suppliers/save', supplier_fields,request('suppliers')),'POS-24 add synthetic supplier')['id'])
    barcode, name, category = '2000000000046','TEST-P24-MILK','P24 Dairy'
    item = int(json_ok(post('items/save',{
        'name':name,'category':category,'item_number':barcode,'description':'',
        'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'30','qty_per_pack':'1',
        'unit_price':'200','cost_price':'150','reorder_level':'0','pack_name':'piece',
        f'quantity_{old_source}':'0',f'quantity_{other}':'0',
    },request('items')), 'POS-24 create milk barcode and immutable base unit fixture')['id'])
    return old_source, other, supplier, barcode, name, category, item

def restricted_client(source):
    db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
       " VALUES('POS24','Restricted','','','','','','','','','');"
       "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
       " SELECT 'pos24restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
       " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS24' AND p.last_name='Restricted';")
    employee=sql_num("SELECT person_id FROM T_employees WHERE username='pos24restricted'")
    for module in ('items','sales','receivings'):
        db(f"INSERT IGNORE INTO T_grants(permission_id,person_id) VALUES ('{module}',{employee});"
           f"INSERT IGNORE INTO T_grants(permission_id,person_id) SELECT permission_id,{employee} FROM T_permissions "
           f"WHERE module_id='{module}' AND location_id={source}")
    limited=run_path(str(HERE/'pos-phase1.py'))
    page=limited['request']('login')
    check('login-form' not in limited['post']('login',{'username':'pos24restricted','password':'pointofsale'},page),'POS-24 limited cashier session')
    return limited

def snapshot(item):
    return [
        db('SELECT sale_id, sale_time, customer_id, employee_id, sale_status FROM T_sales ORDER BY sale_id'),
        db('SELECT * FROM T_sales_payments ORDER BY sale_id,payment_type'),
        db('SELECT * FROM T_customer_receivables ORDER BY sale_id'),
        db('SELECT * FROM T_customer_collection_receipts ORDER BY receipt_id'),
        db(f'SELECT sale_id,line,item_cost_price,item_unit_price,quantity_purchased FROM T_sales_items WHERE item_id={item} ORDER BY sale_id,line'),
    ]

def quantity(item,location):
    return sql_dec(f'SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id={location}')

def movements(item):
    return db(f'SELECT trans_location,trans_inventory,trans_comment FROM T_inventory WHERE trans_items={item} ORDER BY trans_id')

def create_sale(item, category, barcode, name, source):
    path='config/inventoryRules'
    post(path, {'scope':'category','target':category,'mode':'block','max_deficit':''}, request(path))
    post(path, {'scope':'item','target':str(item),'mode':'warn','max_deficit':'2.500'}, request(path))
    page=post('sales/changeMode',{'mode':'sale'},request('sales'))
    for _ in range(5):
        page=post('sales/add',{'item':barcode},page)
    page=post('sales/addPayment',{'payment_type':cash,'amount_tendered':'1000','complete_after_payment':'0'},page)
    key=re.search(r'name="inventory_request_key" value="([0-9a-f]{32})"',page).group(1)
    payload={'inventory_request_key':key}
    before=snapshot(item)
    m0=movements(item)
    deny=post('sales/complete',payload,page)
    check(snapshot(item)==before and movements(item)==m0 and quantity(item,source)==0,
          'POS-24 denied deficit beyond item cap, no sale/payment/debt/stock writes')
    # Owner account carries [sales_stock_exception] from the migration.
    payload['stock_exception_reason']='POS24 synthetic late milk; one documented approval'
    approved=post('sales/complete',payload,deny)
    latest=sql_num(f'SELECT MAX(sale_id) FROM T_sales_items WHERE item_id={item}')
    sale_lines=db(f'SELECT line,item_cost_price,item_unit_price,quantity_purchased FROM T_sales_items WHERE sale_id={latest} AND item_id={item}')
    check(quantity(item,source)==-5 and name in approved and len(sale_lines)==1 and tuple(map(Decimal,sale_lines[0][1:]))==(150,200,5),
          'POS-24 scoped manager exception approves only sale of 5; original unit price and cost fixed', sale_lines)
    one=snapshot(item)
    one_mov=movements(item)
    replay=post('sales/complete',payload,request('sales'))
    check(name in replay and one==snapshot(item) and one_mov==movements(item),
          'POS-24 retried authorized sale returns same receipt without replaying override')
    return latest,int(sale_lines[0][0])

def receive(item,supplier,source,case,units):
    p='quick_receipts'
    ts=fdata(request(p),'quick-receipt-draft')['effective_at']
    before=movements(item)
    start=quantity(item,source)
    result=body(p+'/draft',{
        'supplier_id':supplier,'item_id':item,'location_id':source,'receiving_reference':f'POS24-LATE-{case}',
        'units_received':units,'effective_at':ts,'provisional_unit_cost':'150'
    },p)
    rid=int(result['id'])
    check(movements(item)==before and quantity(item,source)==start,'POS-24 draft leaves stock and ledger unchanged')
    body(f'{p}/authorise/{rid}',{},p)
    n=quantity(item,source)
    after=movements(item)
    check(n==start+Decimal(units)*30 and len(after)==len(before)+1 and after[-1][2]==f'QUICK RECV {rid}',
          'POS-24 authorisation adds captured carton factor once', [start,n,after[-2:]])
    body(f'{p}/authorise/{rid}',{},p)
    check(after==movements(item) and quantity(item,source)==n,'POS-24 quick receipt approval replay adds nothing')
    return rid

def invoice(rid,item,source,suffix,qty,price):
    p='quick_receipts'
    route=f'{p}/invoice/{rid}'
    today=fdata(request(f'{p}/view/{rid}'),'quick-invoice')['invoice_date']
    payload={'invoice_reference':f'POS24-INVOICE-{suffix}','invoice_date':today,
             'base_quantity':str(qty),'net_unit_price':str(price)}
    n=quantity(item,source); m=movements(item); ledger=snapshot(item)
    body(route,payload,p)
    lines=body(f'{p}/view/{rid}')['invoice_lines']
    check(bool(lines) and quantity(item,source)==n and movements(item)==m and snapshot(item)==ledger,
          'POS-24 links invoice without another stock movement or historical editing')
    line_count=len(lines)
    body(route,payload,p)
    lines=body(f'{p}/view/{rid}')['invoice_lines']
    check(len(lines)==line_count and movements(item)==m and snapshot(item)==ledger,
          'POS-24 invoice retry does not duplicate invoice allocation')
    return lines[-1]

def open_episode(item,source):
    rows=db(f'SELECT id,started_at,opening_quantity FROM T_inventory_deficit_periods '
            f'WHERE item_id={item} AND location_id={source} AND open_slot=1')
    check(len(rows)==1 and rows[0][1]!='NULL' and Decimal(rows[0][2])==-5,
          'POS-24 exactly one deficit period starts when stock crosses zero',rows)
    return int(rows[0][0])

def acknowledge_due(pid,source,other,limited):
    page=request('items/inventoryDeficitPeriods')
    post('items/inventoryDeficitSettings', {'due_minutes':'120','escalation_minutes':'1440','revision':'0'},page)
    # Set only the known start of this disposable test period, never an operational timestamp.
    db(f'UPDATE T_inventory_deficit_periods SET started_at=UTC_TIMESTAMP(6)-INTERVAL 121 MINUTE WHERE id={pid}')
    alerts=f'items/inventoryDeficitPeriods?scope=alerts&location={source}'
    marker=f'data-period="{pid}"'
    queue=request(alerts)
    check(marker in queue, 'POS-24 aged deficit becomes a single internal alert')
    expect_denied(lambda: limited['request'](f'items/inventoryDeficitPeriods?scope=alerts&location={other}'),
                  'POS-24 limited cashier cannot see alerts at other location')
    route=f'items/inventoryDeficitAck/{pid}'
    for _ in range(2):
        post(route,{'stage':'1'},queue)
    check(db(f'SELECT count(*) FROM T_inventory_deficit_ack WHERE period_id={pid} AND stage=1')==[['1']]
          and marker not in request(alerts), 'POS-24 acknowledgement is once-only and stops repeated alert')
    detail=request(f'items/inventoryDeficitPeriod/{pid}')
    note='POS24 acceptance: milk carton was waiting on floor'
    post(f'items/inventoryDeficitNote/{pid}',{'reason':'POS24 synthetic delay','note':note},detail)
    check(note in request(f'items/inventoryDeficitPeriod/{pid}'),'POS-24 reason and note remain in location-scoped history')

def period_after_intake(pid, closed=False):
    x=db(f'SELECT closed_at,closing_quantity,open_slot FROM T_inventory_deficit_periods WHERE id={pid}')[0]
    if closed:
        check(x[0]!='NULL' and Decimal(x[1])==25 and x[2]=='NULL',
              'POS-24 full coverage closes same episode at positive stock',x)
    else:
        check(x==['NULL','NULL','1'], 'POS-24 partial arrival keeps original deficit open',x)

def read_balance(item,loc,target):
    return body(f'receivings/stockAsOf?item_id={item}&location_id={loc}&as_of={target}')

def transfer_and_reverse(item, barcode, source, other, limited):
    p='receivings'
    q=request(p)
    q=post(f'{p}/changeMode',{'mode':'requisition'},q)
    q=post(f'{p}/changeMode',{'mode':'requisition','stock_source':source,'stock_destination':other},q)
    q=post(f'{p}/add',{'item':barcode},q)
    line=re.search(r'id="cart_(\d+)"',q).group(1)
    q=post(f'{p}/editItem/{line}',{'description':'','serialnumber':'','quantity':'4','price':'150','receiving_quantity':'1',
                               'discount':'0','discount_type':'0'},q)
    key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',q).group(1)
    fields={'receiving_request_key':key,'payment_type':cash}
    start=movements(item); ledger=snapshot(item)
    rec=post(f'{p}/requisitionComplete',fields,q)
    rid=sql_num(f"SELECT receiving_id FROM T_receivings WHERE request_key='{key}'")
    check(f'RECV {rid}' in rec and (quantity(item,source),quantity(item,other))==(21,4)
          and sorted((int(loc),Decimal(qty)) for loc,qty,ref in movements(item)[len(start):]) == sorted([(source,Decimal(-4)),(other,Decimal(4))]),
          'POS-24 controlled transfer moves exactly four across both authorised locations')
    day_html=request(f'inventorycosting?location={source}')
    today=datetime.fromisoformat(unescape(re.search(r'name="through" value="([^"]+)"',day_html).group(1))).date()
    now=read_balance(item,source,today.isoformat())
    before=read_balance(item,source,(today-timedelta(days=1)).isoformat())
    check(Decimal(str(now['ledger_balance']))==21 and Decimal(str(before['ledger_balance']))==0 and now['reconciled_current'],
          'POS-24 historic and current balance reconcile across inventory sources', [before.get('ledger_balance'),now.get('ledger_balance')])
    expect_denied(lambda:body(f'receivings/stockAsOf?item_id={item}&location_id={other}&as_of={today.isoformat()}',client=limited),
                  'POS-24 restricted cashier cannot query other location balance')
    old=db(f'SELECT * FROM T_receivings WHERE receiving_id={rid}')
    result=json.loads(post(f'{p}/delete/{rid}',{'reason':'POS24 transfer sent to wrong location'},request(p)))
    retry=json.loads(post(f'{p}/delete/{rid}',{'reason':'POS24 transfer sent to wrong location'},request(p)))
    check(result.get('success') and retry.get('success') and result['reversal_id']==retry['reversal_id']
          and old==db(f'SELECT * FROM T_receivings WHERE receiving_id={rid}')
          and (quantity(item,source),quantity(item,other))==(25,0)
          and len(movements(item))==len(start)+4 and snapshot(item)==ledger,'POS-24 transfer reversal keeps original and records one balanced opposite pair')
    now=read_balance(item,source,today.isoformat())
    check(Decimal(str(now['ledger_balance']))==25 and now['reconciled_current'],
          'POS-24 balance-as-of reconciles again after recorded reversal')

def mobile_review(item_name,source):
    chromium=os.environ.get('POS_CHROMIUM_EXECUTABLE')
    if not chromium:
        raise AssertionError('POS-24 requires Playwright Chromium for the signed-in Arabic browser gate')
    from playwright.sync_api import sync_playwright
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=chromium,args=['--no-zygote','--disable-dev-shm-usage'])
        mobile=browser.new_context(**p.devices['Pixel 7'],service_workers='block')
        mobile.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
        page=mobile.new_page()
        page.goto(base+'/login')
        page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
        page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
        with page.expect_response(lambda r: r.url==base+'/login' and r.request.method=='POST'):
            page.locator('button[type=submit],input[type=submit]').first.click()
        ok=page.goto(f'{base}/items/inventoryDeficitPeriods?scope=closed&location={source}')
        check(ok.ok and item_name in page.locator('body').inner_text() and page.locator('[dir=rtl]').count()>0,
              'POS-24 signed-in Arabic RTL mobile sees closed deficit period')
        browser.close()

def cost_settle(item,source,sale,line,sources,limited):
    from uuid import uuid4
    d=db(f'SELECT deficit_id,base_quantity,saved_unit_cost FROM T_inventory_deficit_sales WHERE sale_id={sale} AND line={line}')
    check(len(d)==1 and tuple(map(Decimal,d[0][1:]))==(5,150),'POS-24 five deficient sale units captured with saved cost',d)
    deficit=int(d[0][0])
    frozen=snapshot(item); m=movements(item); n=quantity(item,source)
    path=f'inventorycosting?location={source}'
    page=request(path)
    first_id=int(sources[0]['invoice_line_id'])
    other_id=int(sources[1]['invoice_line_id'])
    expect_denied(lambda:limited['request'](path),'POS-24 limited cashier cannot settle owner costs')
    key=uuid4().hex
    a={'location':source,'deficit_id':deficit,'invoice_line_id':first_id,
       'quantity':'2','reason':'POS24 explicit supplier allocation A','request_key':key,'posting_date':'2000-01-01'}
    result=post('inventorycosting/settle',a,page)
    replay=post('inventorycosting/settle',a,result)
    row=db(f'SELECT entry_id,posting_date,base_quantity,cost_delta FROM T_inventory_cost_entries WHERE deficit_id={deficit}')
    today=unescape(re.search(r'name="through" value="([^"]+)"',page).group(1))
    check(len(row)==1 and row[0][1]==today
          and tuple(map(Decimal,row[0][2:]))==(2,60) and f'cost-entry-{row[0][0]}' in replay,
          'POS-24 first partial cost allocation: two × (180−150) = 60; exact replay',row)
    expect_denied(lambda:post('inventorycosting/settle',a|{'quantity':'1'},result),
                  'POS-24 reused settlement key cannot change approved allocation',(409,))
    post('inventorycosting/settle',{
        'location':source,'deficit_id':deficit,'invoice_line_id':other_id,'quantity':'3',
        'reason':'POS24 explicit second supplier allocation','request_key':uuid4().hex,
    },request(path))
    final=db(f'SELECT SUM(base_quantity),SUM(cost_delta),COUNT(*) FROM T_inventory_cost_entries WHERE deficit_id={deficit}')
    # Three more at 170 add 60; the original sale and cash/receivables stay untouched.
    check(tuple(map(Decimal,final[0]))==(5,120,2) and frozen==snapshot(item)
          and m==movements(item) and n==quantity(item,source),
          'POS-24 explicit cost adjustments total 120, no historic sale/cash/debt/stock changes',final)

def main():
    source,other,supplier,barcode,name,category,item=fixture()
    limited=restricted_client(source)
    sale,line=create_sale(item,category,barcode,name,source)
    pid=open_episode(item,source)
    acknowledge_due(pid,source,other,limited)
    a=receive(item,supplier,source,'PARTIAL','0.1')
    period_after_intake(pid)
    first=invoice(a,item,source,'A',2,180)
    b=receive(item,supplier,source,'BALANCE','0.9')
    period_after_intake(pid,closed=True)
    other_source=invoice(b,item,source,'B',3,170)
    invoice(a,item,source,'A-RESIDUAL',1,180)
    invoice(b,item,source,'B-RESIDUAL',24,170)
    check(quantity(item,source)==25 and quantity(item,other)==0,
          'POS-24 arrival +3 then +27 covers five missing units and leaves exactly 25')
    cost_settle(item,source,sale,line,[first,other_source],limited)
    transfer_and_reverse(item,barcode,source,other,limited)
    mobile_review(name,source)
    print('POS-24 integrated journey complete',flush=True)

if __name__ == '__main__':
    main()
