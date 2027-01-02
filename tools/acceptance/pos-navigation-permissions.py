#!/usr/bin/env python3
"""Real authorization checks with synthetic employees in a disposable POS lab only."""
import os
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from uuid import uuid4
from playwright.sync_api import sync_playwright

h=run_path(str(Path(__file__).with_name('pos-phase1.py')))
base,db,schema=h['base'],h['db'],h['schema']
assert __debug__ and urlsplit(base).hostname=='127.0.0.1' and schema.startswith('pos40_workspace_') and schema.endswith('_test')
assert db('SELECT DATABASE()')==[[schema]]
supplier=db('SELECT person_id FROM T_suppliers WHERE deleted=0 LIMIT 1')[0][0]
ledger='CHECKSUM TABLE T_purchase_supplier_payments,T_purchase_supplier_terms,T_purchase_currency_invoices,T_inventory'
before=db(ledger)
admin=os.environ['POS_TEST_USERNAME']; password=os.environ['POS_TEST_PASSWORD']
h['post']('login',{'username':admin,'password':password},h['request']('login'))
cases=[
    ('supplier', {'suppliers':'suppliers'}, {'suppliers'}, {'supplier-payables','purchase-supplier-reports','purchase-fx','fx-retail'}),
    ('receiving-payable', {'receivings':'receivings','receivings_stock':'receivings_stock','purchase_supplier_pay':'purchase_supplier_pay'}, {'receivings','supplier-payables'}, {'suppliers','purchase-supplier-reports','purchase-fx','fx-retail'}),
    ('reports', {'reports':'reports','reports_sales':'reports_sales'}, {'reports'}, {'supplier-payables','purchase-supplier-reports','purchase-fx','fx-retail'}),
]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    for name,grants,visible,hidden in cases:
        fields=h['fdata'](h['request']('employees/view'),'employee_form')
        fields={k:v for k,v in fields.items() if not k.startswith('grant_')}
        username='nav_'+uuid4().hex[:10];secret='Nav-Test-1234!'
        fields.update(first_name='Navigation',last_name='Fixture',email='',username=username,password=secret,repeat_password=secret,language='ar-EG:arabic',grant_home='home')
        fields.update({'grant_'+k:v for k,v in grants.items()})
        h['json_ok'](h['post']('employees/save',fields,h['request']('employees/view')),'restricted navigation fixture')
        ctx=browser.new_context(viewport={'width':390,'height':900},service_workers='block')
        page=ctx.new_page()
        page.goto(base+'/login');page.fill('#input-username',username);page.fill('[name=password]',secret);page.click('#submit-button');page.wait_for_url('**/home')
        menu=set(page.locator('.pos-app-menu ul a').evaluate_all('els=>els.map(a=>new URL(a.href).pathname.replace(/^\\//,""))'))
        assert visible<=menu and not hidden.intersection(menu),(name,menu)
        if name=='supplier':
            assert page.goto(base+'/suppliers/profile/'+supplier).ok
            assert page.locator('#supplier-profile-destinations a').count()==1
        elif name=='receiving-payable':
            assert page.goto(base+'/supplier-payables').ok
            assert page.locator('#supplier-invoices, #supplier-payables-title').count()>0
            response=page.goto(base+'/suppliers/profile/'+supplier)
            assert '/no_access' in page.url or response.status in (403,404)
        else:
            assert page.goto(base+'/reports').ok
            assert page.locator('.rw-report-card[href*="purchase-supplier-reports"]').count()==0
        for route in hidden.intersection({'supplier-payables','purchase-supplier-reports','purchase-fx','fx-retail'}):
            response=page.goto(base+'/'+route)
            assert '/no_access' in page.url or response.status in (403,404),(name,route,response.status,page.url)
        print('PASS real restricted navigation:',name,flush=True)
        ctx.close()
    browser.close()
assert db(ledger)==before
print('PASS protected finance/inventory state unchanged',flush=True)
