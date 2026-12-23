#!/usr/bin/env python3
"""Read-only native financial PDF projections after an isolated ledger reconciliation."""
import json, re, os, unicodedata
from subprocess import run
from pathlib import Path
from runpy import run_path
from urllib.parse import urlencode
from playwright.sync_api import sync_playwright, expect
f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h,day,shift=f['h'],str(f['today']),f['shift']
def get(path, **params):
    return json.loads(h.request(path+'?'+urlencode({k+'[]' if isinstance(v,list) else k:v for k,v in params.items()},doseq=True)))
def rows(doc): return [r for s in doc['sections'] if s['type']=='table' for r in s['rows']]
def pairs(doc): return {p[0]:p[1] for s in doc['sections'] if s['type']=='summary' for p in s['values']}
def check(ok,label,detail=None): h.check(ok,label,detail)
def pdf(path, **params): return get(path,format='pdf-data',**params)
def compare(path, **params):
    args=dict(start_date=day,end_date=day,search='',sort='sale_id',order='asc',limit=1,offset=0)
    args.update(params)
    grid=get(path,**args); doc=pdf(path,**args)
    check(len(rows(doc))==grid['total'],path+' prints all filtered rows (not page 1)',(len(rows(doc)),grid['total']))
    check(doc['version']==1 and doc['rtl'] and doc['paper']=='a4',path+' shared RTL document')
    return doc
# Test a saved immutable price batch without publishing or changing any stock/item prices.
h.db("INSERT INTO T_fx_retail_batches(request_key,signature,actor_id,recorded_at,payload) VALUES (REPEAT('a',64),REPEAT('b',64),1,NOW(),'[{\"item_id\":1,\"sku\":\"2000000000015\",\"name\":\"حليب تجربة\",\"unit\":\"piece\",\"old_price\":\"200\",\"new_price\":\"300\"}]')")
batch=int(h.db('SELECT MAX(batch_id) FROM T_fx_retail_batches')[0][0])
snapshot=h.db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_pos_cash_movements,T_expenses,T_purchase_supplier_payments')
sales=compare('sales/search',search='POS42Reconciliation',columns=['sale_id','amount_due','paid_amount','remaining_amount'])
check(len(rows(sales))>=2 and len(rows(sales)[0])==4,'sales visible columns and customer search')
check([h.money(pairs(sales)[k]) for k in ['إجمالي البيع','المدفوع حتى الآن','المتبقي على الحساب']]==[45000,15000,30000],'sales totals match cumulative paid and debt')
expenses=compare('expenses/search',sort='expense_id')
check(h.money(pairs(expenses)['قيمة المصاريف'])==50,'all seven expense routes total 50 YER')
none=compare('expenses/search',sort='expense_id',search='NONEXISTENT-FINANCIAL-PRINT')
check(not rows(none) and all('0' in value for value in pairs(none).values()),'no matching expenses or payment totals')
legacy=compare('cashups/search',sort='cashup_id')
detail=pdf('cash_drawers',shift=shift,scope='all')
summary=pdf('cash_drawers',shift=shift,scope='summary')
check(len(rows(detail))>len(rows(summary)), 'shift print all includes movements, summary excludes them')
check(rows(summary)[0][1:]==['25,000','25,000','0'] and rows(summary)[1][1:]==['5,000','5,000','0'],'cash and bank reconcile independently')
hist=pdf('cash_drawers',tab='history')
check(len(rows(hist))>0,'history contains closed shifts')
report=pdf('purchase-supplier-reports/print',through=day,**{'from':day},scope='all')
check(report['version']==1,'supplier report native projection')
check(len(rows(report))>=7,'supplier statement contains balances, activity, aging and cash')
current=pdf('purchase-supplier-reports/print',through=day,scope='activity',columns=['reference','currency','amount'],**{'from':day})
check(len(rows(current))==3 and len(rows(current)[0])==3,'supplier current tab and selected columns')
check(f['forbidden'](lambda:pdf('purchase-supplier-reports/print',scope='activity',columns=['private']),422),'supplier invalid column rejected')
check(f['forbidden'](lambda:pdf('sales/search',start_date=day,end_date=day,search='',columns=['private']),422),'unknown columns rejected')
check(f['forbidden'](lambda:pdf('sales/search',start_date=day,end_date=day,search='',filters=['location_id']),422),'unknown filters rejected')
fx=pdf('fx-retail/batch/'+str(batch))
check(rows(fx)==[['حليب تجربة · #1 2000000000015 piece','200','300']],'saved price batch prints unchanged original and new prices')
check(snapshot==h.db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_pos_cash_movements,T_expenses,T_purchase_supplier_payments'),'native PDF endpoints are read-only')
from urllib.error import HTTPError
def denied(path, **args):
    try: result=pdf(path,**args)
    except HTTPError as error: return error.code in (403,404)
    except json.JSONDecodeError: return True # existing Secure_Controller denies by rendering/redirecting to an HTML page
    return result.get('version')!=1
f['fixture']['switch']('cashier_a')
check(denied('sales/search',start_date=day,end_date=day,search=''),'cashier without reporting grant cannot access daily sales PDF')
check(denied('purchase-supplier-reports/print',scope='drawer'),'restricted employee cannot read supplier cash PDF')
other_shift=int(h.db("SELECT MAX(s.id) FROM T_pos_cash_shifts s JOIN T_employees e ON e.person_id=s.assigned_employee_id WHERE e.username='cashier_b'")[0][0])
check(denied('cash_drawers',shift=other_shift,scope='all'),'cashier cannot read another assigned shift PDF')
f['fixture']['switch']('admin')
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--disable-dev-shm-usage'])
    page=browser.new_page(viewport={'width':390,'height':844},accept_downloads=True)
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith((h.base,'blob:','data:')) else route.abort())
    page.goto(h.base+'/login')
    page.locator('[name=username]').fill('admin');page.locator('[name=password]').fill('pointofsale');page.locator('#login-form button[type=submit]').click()
    for path in ('sales/manage','expenses','cashups/history','cash_drawers?shift='+str(shift),'cash_drawers?tab=history','purchase-supplier-reports',f'fx-retail/batch/{batch}',f'reports/summary_payments/{day}/{day}',f'reports/detailed_sales/{day}/{day}/all'):
        page.goto(h.base+'/'+path);page.wait_for_load_state('networkidle');page.evaluate('()=>{window.print=()=>{throw Error("browser print prohibited")}}')
        launch=page.locator('[data-financial-print-source]').first
        print('BROWSER',path,launch.count(),flush=True);expect(launch).to_be_attached()
        ident=launch.get_attribute('data-dialog').removesuffix('-dialog')
        page.locator('#'+ident+'-launch').click()
        page.locator('#'+ident+'-generate').click()
        try: expect(page.locator('#'+ident+'-download')).to_be_visible(timeout=12000)
        except AssertionError:
            print('BROWSER_STATUS',page.locator('#'+ident+'-status').inner_text(),flush=True);raise
        with page.expect_download() as d: page.locator('#'+ident+'-download').click()
        file=Path(d.value.path());raw=file.read_bytes()
        check(raw.startswith(b'%PDF') and len(raw)>5000,path+' browser native PDF download',len(raw))
        text=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',text) if unicodedata.category(c)!='Cf')
        check(not any(mark in text.lower() for mark in ('http://','https://','herd','127.0.0.1')) and re.search('[\u0600-\u06ff]',text),path+' Arabic text, no browser URL or Herd')
        if path.startswith('cash_drawers?shift'):
            check('25,000' in text and '5,000' in text,'downloaded shift PDF contains exact cash and bank balances')
        if path.startswith('reports/detailed_sales'):
            check('Fixture Milk' in text and 'POS42Reconcil' in text,'detail PDF includes actual item rows')
        page.locator('#'+ident+'-close').click()
    page.set_viewport_size({'width':1280,'height':900})
    for path in ('sales/manage',f'reports/detailed_sales/{day}/{day}/all'):
        page.goto(h.base+'/'+path);page.wait_for_load_state('networkidle')
        dlg=page.locator('[data-financial-print-source]').first.get_attribute('data-dialog')
        ident=dlg.removesuffix('-dialog')
        page.locator('#'+ident+'-launch').click();page.locator('#'+ident+'-generate').click()
        expect(page.locator('#'+ident+'-download')).to_be_visible(timeout=12000)
        with page.expect_download() as d: page.locator('#'+ident+'-download').click()
        check(Path(d.value.path()).read_bytes().startswith(b'%PDF'),path+' desktop PDF download')
        page.locator('#'+ident+'-close').click()
    browser.close()
print('FINANCIAL PRINT ACCEPTANCE PASS')
