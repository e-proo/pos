#!/usr/bin/env python3
"""Isolated report projection contract (no payment or receipt writes from routes).
Run on an empty localhost test DB with POS-32/34 migrations, or use
--contract-fixture when independently verifying POS-35 before integration.
"""
import csv
import os
import sys
from datetime import timedelta
from io import StringIO
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from zoneinfo import ZoneInfo
from datetime import datetime

helpers = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, request, post, check = [helpers[x] for x in ('base', 'schema', 'db', 'request', 'post', 'check')]
assert urlsplit(base).hostname in {'localhost', '127.0.0.1'} and 'acceptance' in schema
assert db('SELECT DATABASE()') == [[schema]]
assert db('SELECT COUNT(*) FROM T_sales') == [['0']]
assert db('SELECT COUNT(*) FROM T_suppliers') == [['0']]
assert db('SELECT COUNT(*) FROM T_purchase_fx_rates') == [['0']]
if '--contract-fixture' in sys.argv:
    db("""
    CREATE TABLE T_purchase_currency_invoices (
      invoice_id BIGINT PRIMARY KEY, supplier_id INT, invoice_date DATE,
      currency_code CHAR(3), invoice_total DECIMAL(19,4), historical_yer_total DECIMAL(19,4),
      invoice_reference VARCHAR(80), yer_per_unit DECIMAL(20,8), status VARCHAR(12), voided_at DATETIME NULL);
    CREATE TABLE T_purchase_supplier_terms (invoice_id BIGINT PRIMARY KEY, due_date DATE NULL, recorded_at DATETIME);
    CREATE TABLE T_purchase_supplier_payments (
      payment_id BIGINT PRIMARY KEY, invoice_id BIGINT, payment_date DATE, invoice_amount DECIMAL(19,4),
      payment_currency CHAR(3), payment_amount DECIMAL(19,4), actual_yer_amount DECIMAL(19,4),
      historical_yer_amount DECIMAL(19,4), payment_method VARCHAR(12), cash_up_id INT NULL,
      reference VARCHAR(80), reversal_of_id BIGINT NULL);
    """)
else:
    raise SystemExit('Contract fixture requires --contract-fixture; integrated smoke test is POS-36.')

today = datetime.now(ZoneInfo('Asia/Aden')).date()
day = lambda offset: (today + timedelta(days=offset)).isoformat()
db("""
INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)
VALUES('POS35','Supplier','','','','','','','','','');
INSERT INTO T_suppliers(person_id,company_name,account_number,deleted,agency_name,category)
SELECT person_id,'=Synthetic Supplier','',0,'',0 FROM T_people WHERE first_name='POS35' AND last_name='Supplier';
""")
supplier = int(db("SELECT person_id FROM T_suppliers")[0][0])
db(f"""
INSERT INTO T_purchase_currency_invoices VALUES
 (1,{supplier},'{day(-10)}','SAR',100,41300,'+INV-SAR',413,'posted',NULL),
 (2,{supplier},'{day(-41)}','SAR',10,4130,'OPEN-SAR',413,'posted',NULL),
 (3,{supplier},'{day(-7)}','USD',20,28000,'OPEN-USD',1400,'posted',NULL),
 (4,{supplier},'{day(-3)}','YER',600,600,'OPEN-YER',1,'posted',NULL),
 (5,{supplier},'{day(-3)}','YER',900,900,'UNCLASSIFIED',1,'posted',NULL),
 (6,{supplier},'{day(-7)}','YER',70,70,'VOID-YER',1,'void','{day(-2)} 09:00:00'),
 (7,{supplier},'{day(-8)}','SAR',5,2250,'REFUND-SAR',450,'posted',NULL),
 (8,{supplier},'{day(-31)}','YER',39,39,'LATE-RECOGNITION',1,'posted',NULL);
INSERT INTO T_purchase_supplier_terms VALUES
 (1,'{day(-2)}','{day(-10)} 08:00:00'), (2,'{day(-31)}','{day(-41)} 08:00:00'),
 (3,NULL,'{day(-7)} 08:00:00'), (4,'{day(0)}','{day(-3)} 08:00:00'), (6,'{day(0)}','{day(-7)} 08:00:00'),
 (7,'{day(-5)}','{day(-8)} 08:00:00'), (8,NULL,'{day(-1)} 08:00:00');
INSERT INTO T_purchase_supplier_payments VALUES
 (1,1,'{day(-5)}',40,'YER',18000,18000,16520,'cash',17,'P-40',NULL),
 (2,1,'{day(-3)}',60,'SAR',60,25200,24780,'bank',NULL,'P-60',NULL),
 (3,7,'{day(-6)}',5,'YER',2250,2250,2250,'cash',17,'P-5',NULL),
 (4,7,'{day(-1)}',5,'YER',2250,2250,2250,'cash',18,'R-5',3),
 (5,2,'{day(-2)}',2,'SAR',2,800,826,'cash',NULL,'P-CASH-SAR',NULL);
INSERT INTO T_purchase_fx_rates(currency_code,yer_per_unit,effective_at,recorded_at,source_reference,recorded_by,request_key,request_signature)
VALUES ('SAR',450,'{day(-2)} 00:00:00','{day(-2)} 00:00:00','fixture',1,REPEAT('a',64),REPEAT('b',64));
""")
tables = 'T_purchase_currency_invoices,T_purchase_supplier_terms,T_purchase_supplier_payments,T_purchase_fx_rates,T_cash_up,T_items,T_inventory,T_sales'
before = db('CHECKSUM TABLE ' + tables)
post('login', {'username':'admin','password':'pointofsale'}, request('login'))
conf = request('config')
locale = helpers['fdata'](conf, 'locale_config_form')
locale.update(language='ar-EG:arabic', number_locale='en_US', currency_symbol='ر.ي', currency_code='YER',
              timezone='Asia/Aden', dateformat='Y-m-d', timeformat='H:i:s', currency_decimals='0', tax_decimals='2',
              quantity_decimals='0', cash_decimals='0', country_codes='YE', payment_reference_code_min='3',
              payment_reference_code_max='40')
locale.pop('date_or_time_format', None)
helpers['json_ok'](post('config/saveLocale',locale,conf),'Arabic and shop timezone configured')
check('purchase-supplier-reports' in request('receivings'), 'owner report link from native receiving')
root = 'purchase-supplier-reports'
q = urlencode(dict(from_=day(-9),through=today.isoformat())).replace('from_=', 'from=')
query = f'?{q}&supplier_id={supplier}'
page = request(root + query)
check('كشوف الموردين وفروقات الصرف' in page and 'UNCLASSIFIED' not in page, 'Arabic report excludes unclassified invoice')
aging_page = request(root + query + '&tab=aging_totals')
check('data-report-section="aging_totals"' in aging_page and 'data-amount="day_31_60">8.0000' in aging_page
      and 'data-report-section="balances"' not in aging_page, 'separate aging summary groups 31-day balance')
def report_csv(query, get=request):
    return list(csv.DictReader(StringIO(get(root + '/export' + query).lstrip('\ufeff'))))
rows = report_csv(query)
one = lambda pred: next(r for r in rows if pred(r))
payments = [r for r in rows if r['invoice_reference'] == "'+INV-SAR" and r['kind'] == 'payment']
check([(r['date'], r['historical_yer'], r['actual_yer'], r['realized_loss_yer']) for r in payments] ==
      [(day(-5),'-16520.0000','18000.0000','1480.0000'), (day(-3),'-24780.0000','25200.0000','420.0000')],
      'actual dated payments: historical 41300, actual 43200, losses 1480 and 420')
check(all(r['supplier'] in ("'=Synthetic Supplier",'') for r in rows), 'CSV neutralizes formula-capable supplier and invoice text')
aging = [r for r in rows if r['section'] == 'aging']
check(not any(r['invoice_id'] == '1' for r in aging), 'paid invoice fully absent from open balances')
check(one(lambda r:r['invoice_id']=='2' and r['section']=='aging')['aging_bucket']=='day_31_60', '31-day boundary assigned correctly')
check(one(lambda r:r['invoice_id']=='3' and r['section']=='aging')['estimate_yer']=='', 'missing USD quote stays unestimated')
check(one(lambda r:r['invoice_id']=='4' and r['section']=='aging')['aging_bucket']=='current', 'today due is not overdue')
a = one(lambda r:r['invoice_id']=='2' and r['section']=='aging')
check([a['closing'],a['historical_yer'],a['estimate_yer'],a['estimated_loss_yer']] ==
      ['8.0000','3304.0000','3600.0000','296.0000'], 'SAR open estimate separate from historical balance')
a = one(lambda r:r['currency']=='SAR' and r['section']=='balances')
check([a['opening'], a['closing'], a['realized_loss_yer']] ==
      ['110.0000','13.0000','1874.0000'], 'opening and closing do not mix currencies; gain reduces realized loss')
returned = one(lambda r:r['section']=='drawer' and r['drawer']=='18')
check([returned['cash_returned_yer'],returned['cash_net_yer']] == ['2250.0000','-2250.0000'], 'refund returns cash to its separately linked drawer')
excluded = one(lambda r:r['section']=='cash_outside_drawer')
check([excluded['payment_currency'],excluded['payment_amount']] == ['SAR','2.0000'], 'foreign cash excluded from YER drawer')
previous = report_csv(f'?from={day(-9)}&through={day(-4)}&currency=YER')
check(any(r['invoice_id']=='6' and r['section']=='aging' for r in previous), 'future void does not erase earlier open invoice')
check(not any(r['invoice_id']=='8' for r in previous), 'later terms recognition does not add a liability to past close')
a = one(lambda r:r['invoice_id']=='8' and r['section']=='activity')
check((a['date'],a['invoice_date'])==(day(-1),day(-31)), 'preserve original invoice date distinct from recognition date')
check(not any(r['kind']=='refund' for r in report_csv(f'?from={day(-9)}&through={day(-2)}')), 'later reversal does not rewrite past reporting')
for path in ('?from=2020-02-30', '?from%5B%5D=2020-02-02', '?currency=EUR', '?supplier_id=0'):
    try:
        request(root + path)
    except HTTPError as exc:
        check(exc.code==422, 'bad or ambiguous report filter rejected')
    else:
        raise AssertionError(path)

db("""
INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)
VALUES('POS35','Restricted','','','','','','','','',''),('POS35','Reader','','','','','','','','','');
INSERT INTO T_employees(username,password,person_id,deleted,hash_version)
SELECT CONCAT('pos35',LOWER(p.last_name)),e.password,p.person_id,0,e.hash_version
 FROM T_employees e CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS35' AND p.last_name IN ('Restricted','Reader');
INSERT INTO T_grants(permission_id,person_id,menu_group)
 SELECT g.permission_id,e.person_id,g.menu_group FROM T_grants g CROSS JOIN T_employees e
 WHERE g.person_id=1 AND e.username IN ('pos35restricted','pos35reader') AND g.permission_id IN ('receivings','receivings_stock');
INSERT INTO T_grants(permission_id,person_id,menu_group)
 SELECT 'purchase_supplier_reports',person_id,'--' FROM T_employees WHERE username='pos35reader';
""")
for username in ('pos35restricted','pos35reader'):
    clerk = run_path(str(Path(__file__).with_name('pos-phase1.py')))
    get = clerk['request']
    clerk['post']('login', {'username':username,'password':'pointofsale'}, get('login'))
    check((root in get('receivings')) == (username=='pos35reader'), f'{username} native report link follows permission')
    for route in ('', '/print','/export'):
        try:
            html = get(root + route + query)
        except HTTPError as exc:
            check(username=='pos35restricted' and exc.code==403, f'clerk denied {route}')
        else:
            check(username=='pos35reader' and 'data-report-section="drawer"' not in html and not any(
                r.get('section','').startswith(('drawer','cash_outside_')) for r in csv.DictReader(StringIO(html.lstrip('\ufeff')))
            ), f'delegated read {route} omits drawer without cash permission')
    try:
        get(root + query + '&tab=drawer')
    except HTTPError as exc:
        check(exc.code == 403, f'{username} denied direct drawer tab')
    else:
        raise AssertionError('drawer tab available without cash permission')
check(db('CHECKSUM TABLE ' + tables)==before,'reports, print and export do not modify finance, FX, inventory, cash or sales tables')

from playwright.sync_api import expect, sync_playwright
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
                               args=['--no-proxy-server', '--disable-background-networking'])
    for width in (320,390,1280):
        with browser.new_context(viewport={'width':width,'height':820}, has_touch=width<768, is_mobile=width<768) as ctx:
            ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
            pg=ctx.new_page()
            pg.goto(base+'/login')
            pg.locator('#input-username').fill('admin')
            pg.locator('input[name=password]').fill('pointofsale')
            pg.locator('#submit-button').click()
            resp=pg.goto(base+'/'+root+query,wait_until='load')
            expect(pg.locator('.pos-supplier-report')).to_have_attribute('dir','rtl')
            expect(pg.locator('[data-report-section=balances]')).to_be_visible()
            check(resp.ok and pg.evaluate('document.documentElement.scrollWidth <= innerWidth'),f'Arabic {width}px fits viewport')
            if width==1280:
                pg.goto(base+'/'+root+'/print'+query,wait_until='load')
                pdf=pg.pdf(format='A4')
                check(pdf.startswith(b'%PDF') and len(pdf)>5000,'native Arabic print produces PDF for filtered report')
    browser.close()
