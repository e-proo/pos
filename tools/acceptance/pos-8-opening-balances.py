#!/usr/bin/env python3
"""POS-8: run after pos-phase2.py in the same disposable loopback runtime."""
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from uuid import uuid4

globals().update({k: v for k, v in run_path(str(Path(__file__).with_name('pos-phase1.py'))).items() if not k.startswith('__')})

def expect(code, fn, label):
    try:
        fn()
    except HTTPError as error:
        check(error.code == code, label, error.code)
    else:
        check(False, label)

def hidden(name, page):
    return re.search(r'name="' + name + r'" value="([^"]+)"', page).group(1)

def upload(effective, data):
    boundary = uuid4().hex
    fields = dict(csrf_token, effective_date=effective)
    parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k,v in fields.items()]
    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="balances"; filename="opening.csv"\r\nContent-Type: text/csv\r\n\r\n'.encode())
    parts.append(data.encode() + f'\r\n--{boundary}--\r\n'.encode())
    req = Request(base + '/opening-balances/preview', data=b''.join(parts),
                  headers={'Content-Type': 'multipart/form-data; boundary=' + boundary})
    with http.open(req, timeout=30) as res:
        page = res.read().decode()
    for k,v in re.findall(r'name="([^"]*csrf[^"]*)"[^>]*value="([^"]+)"',page):
        csrf_token[k] = v
    return page

check(urlsplit(base).hostname in {'127.0.0.1','localhost'} and 'acceptance' in schema and db('SELECT DATABASE()') == [[schema]], 'isolated synthetic runtime')
check(db('SELECT COUNT(*) FROM T_customer_opening_balances') == [['0']], 'no previous opening balances')
check('login-form' not in post('login', {'username':'admin','password':'pointofsale'}, request('login')), 'signed in as seeded admin')
cust = int(db("SELECT person_id FROM T_people WHERE first_name='TEST-P1'")[0][0])
customer_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country','comments','tax_id',
                                 'account_number','company_name','discount','package_id','sales_tax_code_id'),'')
customer_fields.update(first_name='TEST-P8',last_name='Opening',date='2026-01-01 00:00:00',employee_id=1)
other = int(json_ok(post('customers/save', customer_fields, request('customers')), 'created second synthetic customer')['id'])
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date()
opening = str(today - dt.timedelta(days=2))
late = str(today - dt.timedelta(days=40))
counts = lambda: db('SELECT (SELECT COUNT(*) FROM T_sales), (SELECT COUNT(*) FROM T_sales_payments), (SELECT COUNT(*) FROM T_inventory)')
snapshot = (counts(), stock(), report(str(today), str(today))['payment_summary'])
page = request(f'opening-balances?customer={cust}')
check('أرصدة مديونيات الافتتاح' in page and f'value="{cust}"' in page, 'Arabic manual form and prefilled customer')
manual = {'customer_id':cust, 'source_ref':'BOOK-1', 'amount':'50000', 'due_date':late, 'effective_date':opening}
expect(422,lambda: post('opening-balances/preview', dict(manual,amount='-1'),page),'negative balances rejected')
page = request('opening-balances')
expect(422,lambda: post('opening-balances/preview', dict(manual,amount='5.25'),page),'fraction rejected when store currency has no decimals')
page = request('opening-balances')
preview = post('opening-balances/preview',manual,page)
key = hidden('key',preview)
check('BOOK-1' in preview and late in preview and db('SELECT COUNT(*) FROM T_customer_opening_balances') == [['0']], 'preview displays reviewed data without writes')
expect(409,lambda: post('opening-balances/approve',{'key':key},preview),'explicit approval required')
preview = post('opening-balances/preview',manual,request('opening-balances'))
key = hidden('key',preview)
ap = {'key':key, 'confirmed':'yes'}
ok = post('opening-balances/approve',ap,preview)
check('تم تسجيل' in ok and key in ok, 'owner approved the exact preview')
post('opening-balances/approve',ap,ok)
check(db('SELECT COUNT(*) FROM T_customer_opening_balances') == [['1']], 'repeated approval does not duplicate')
page = request('opening-balances')
expect(422,lambda: post('opening-balances/preview',manual,page),'same customer/reference rejected on new request')
page = request('opening-balances')
header = 'customer_id,reference,amount,due_date\n'
expect(422,lambda: upload(opening,header+f'{other},BOOK-2,555,\n999999,UNKNOWN,99,\n'),'unknown CSV customer rejects whole batch')
check(db('SELECT COUNT(*) FROM T_customer_opening_balances') == [['1']], 'invalid CSV made no partial writes')
request('opening-balances')
preview = upload(opening,'\ufeff'+header+f'{other},BOOK-2,555,\n{other},BOOK-3,25,\n')
check('BOOK-2' in preview and 'BOOK-3' in preview, 'UTF-8 CSV from Excel previewed')
post('opening-balances/approve',{'key':hidden('key',preview),'confirmed':'yes'},preview)
check(db('SELECT COUNT(*),SUM(original_due),SUM(due_date IS NULL) FROM T_customer_opening_balances') == [['3','50580.00','2']], 'CSV amounts exact; missing dates stay missing')
check((counts(), stock(), report(str(today), str(today))['payment_summary']) == snapshot, 'opening debts do not affect sales, native tenders, inventory or cash')
st = lambda: json.loads(request(f'customers/statement/{cust}?format=json'))
item = next(x for x in st()['invoices'] if x['invoice_number']=='BOOK-1')
oid = int(item['opening_id'])
check(item['sale_id'] is None and item['remaining']=='50000.00', 'opening balance visible without fabricated sale')
overview = json.loads(request('customers/receivables?format=json'))
row = next(row for row in overview['rows'] if int(row['customer_id'])==cust)
check(row['overdue']=='50000.00' and row['days_31_60']=='50000.00', 'original opening due date appears in correct aging bucket')
row = next(row for row in overview['rows'] if int(row['customer_id'])==other)
check(row['undated']=='580.00' and row['overdue']=='0.00', 'undated legacy balances are not marked late')
paypath = f'collections/opening/{oid}'
pp = request(paypath)
kr = hidden('request_key',pp)
receipt = post(paypath, {'request_key':kr,'amount':'10000'},pp)
check('رصيد افتتاحي' in receipt and 'BOOK-1' in receipt and '10000.00' in receipt and '40000.00' in receipt and str(today) in receipt, 'dated Arabic receipt for partial opening collection')
post(paypath, {'request_key':kr,'amount':'10000'},receipt)
check(db('SELECT COUNT(*),SUM(amount),SUM(sale_id IS NULL AND payment_id IS NULL) FROM T_customer_collection_receipts WHERE opening_id IS NOT NULL') == [['1','10000.00','1']], 'replay leaves one cash receipt and no fake sale/payment')
pay = request(paypath)
expect(409,lambda: post(paypath,{'request_key':hidden('request_key',pay),'amount':'40000.01'},pay),'overpayment rejected')
check(next(x for x in st()['invoices'] if int(x['opening_id'] or 0)==oid)['remaining']=='40000.00', 'old balance becomes 40,000')
summary = report(str(today),str(today))['payment_summary']
prior = report(opening,opening)['payment_summary']
check('تحصيل ديون الافتتاح' in summary and '10,000' in summary and 'تحصيل ديون الافتتاح' not in prior,'daily takings include cash on receipt day only')
payments = request(f'reports/summary_payments/{today}/{today}/0/all/0')
payment_text = re.sub(r'\\u([0-9a-f]{4})', lambda m: chr(int(m[1], 16)), payments, flags=re.I)
check('تحصيل ديون الافتتاح' in payment_text and '10,000' in payment_text, 'payment summary includes opening cash')
# Simulate one opened drawer. Existing sales payments must be identical in both reads.
cash_time = dt.datetime.now(ZoneInfo('Asia/Aden'))
cashup = {'open_date': (cash_time-dt.timedelta(minutes=2)).strftime('%Y-%m-%d %H:%M:%S'),
          'close_date': cash_time.strftime('%Y-%m-%d %H:%M:%S'),
          'open_amount_cash':'100','transfer_amount_cash':'0','closed_amount_cash':'0','closed_amount_due':'0',
          'closed_amount_card':'0','closed_amount_check':'0','description':'POS8 synthetic shift'}
json_ok(post('cashups/save',cashup,request('cashups/view')),'opened synthetic drawer through the application')
drawer = int(db("SELECT MAX(cashup_id) FROM T_cash_up")[0][0])
closing = lambda: Decimal(re.search(r'name="closed_amount_cash"[^>]*value="([^"]+)"',request(f'cashups/view/{drawer}')).group(1).replace(',',''))
included = closing()
db("UPDATE T_cash_up SET open_date = (SELECT MAX(received_at) + INTERVAL 2 MINUTE FROM T_customer_collection_receipts WHERE opening_id IS NOT NULL) WHERE description = 'POS8 synthetic shift'")
excluded = closing()
check(included - excluded == Decimal('10000'),'opening cash is included exactly once in the correct drawer window',(included,excluded))
printable = request(f'customers/statementPrint/{cust}?from={opening}&to={today}')
check('data-kind="opening_entry"' in printable and 'data-kind="collection"' in printable and 'BOOK-1' in printable, 'printable statement distinguishes opening balance and receipt')
check((counts(),stock()) == snapshot[:2], 'collection does not fabricate a sale, sale payment or stock movement')

# Restrict a fixture employee who can see customer debt but is not an administrator.
db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS8','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos8restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS8' AND p.last_name='Restricted';"
   "INSERT INTO T_grants(permission_id,person_id,menu_group) SELECT g.permission_id,e.person_id,g.menu_group"
   " FROM T_grants g CROSS JOIN T_employees e WHERE g.person_id=1 AND e.username='pos8restricted'"
   " AND g.permission_id IN ('customers','reports_sales');")
restricted = run_path(str(Path(__file__).with_name('pos-phase1.py')))
login = restricted['request']('login')
check('login-form' not in restricted['post']('login',{'username':'pos8restricted','password':'pointofsale'},login),'restricted employee signed in')
check('BOOK-1' in restricted['request'](f'customers/statement/{cust}'),'restricted employee has authorized account read')
expect(403,lambda: restricted['request']('opening-balances'),'restricted employee cannot open admin entry screen')
expect(403,lambda: restricted['post']('opening-balances/preview',manual,login),'restricted employee cannot preview')
expect(403,lambda: restricted['post']('opening-balances/approve',ap,login),'restricted employee cannot approve')
