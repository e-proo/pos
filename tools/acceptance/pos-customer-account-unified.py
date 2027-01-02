#!/usr/bin/env python3
"""Unified account HTTP, financial, print and responsive browser acceptance.
Run only on a fresh disposable loopback schema; fixture posts synthetic transactions."""
import csv,json,os,re,unicodedata,importlib.util
from datetime import date,timedelta
from pathlib import Path
from decimal import Decimal
from html import unescape
from io import StringIO,BytesIO
from runpy import run_path
from subprocess import run
from urllib.parse import urlencode,parse_qs,urlsplit
from urllib.error import HTTPError
from zipfile import ZipFile
from playwright.sync_api import sync_playwright,expect

resume=os.environ.get('POS_UNIFIED_CUSTOMER_ID')
if resume:
    spec=importlib.util.spec_from_file_location('acceptance',Path(__file__).with_name('pos-phase1.py'))
    h=importlib.util.module_from_spec(spec); spec.loader.exec_module(h)
    assert urlsplit(h.base).scheme=='http' and urlsplit(h.base).hostname in {'127.0.0.1','localhost'}
    assert re.fullmatch(r'pos_[a-z0-9_]*test[a-z0-9_]*',h.schema) and h.db('SELECT DATABASE()')==[[h.schema]]
    cid=int(resume)
    today=date.fromisoformat(h.db(f'SELECT DATE(MAX(sale_time)) FROM T_sales WHERE customer_id={cid}')[0][0])
    yesterday=today-timedelta(days=1)
    snapshot=lambda: h.db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_return_credits,T_customer_collection_receipts,T_pos_linked_returns,T_pos_cash_movements,T_inventory,T_item_quantities')
else:
    f=run_path(str(Path(__file__).with_name('pos-statement-pdf.py')))
    h,cid,today,yesterday,snapshot=(f[key] for key in ('h','cid','today','yesterday','snapshot'))
base=h.base
path=f'customers/statementPrint/{cid}'
before=snapshot()
out=Path(os.environ.get('POS_UNIFIED_OUTPUT','/tmp/pos-unified-acceptance'))
out.mkdir(parents=True,exist_ok=True)
def url(tab,**filters):
    return path+'?'+urlencode({'tab':tab,'range':'all',**filters})
def fetch(tab,**filters): return unescape(h.request(url(tab,**filters)))
def data(tab,scope='report',**filters): return json.loads(h.request(url(tab,format='pdf-data',scope=scope,**filters)))
def check(ok,label): h.check(ok,label)
if not resume or os.environ.get('POS_UNIFIED_RESUME_HTTP'):
    if resume:
        login=h.request('login')
        h.post('login',{'username':'admin','password':'pointofsale'},login)
    summary=fetch('summary')
    check('account-summary-kpis' in summary and '50,000.00' in summary and '10,999.75' in summary and '5,000.00' in summary,
          'summary displays original purchases, cash paid and authoritative period closing')
    ledger_summary=data('summary','ledger')
    check(h.money(ledger_summary['summary'][-1][1])==Decimal('10999.75')
          and any(h.money(pair[1])==50000 for pair in ledger_summary['summary']), 'summary PDF uses the full-period original purchase totals and closing balance')
    check('customer-activity-destinations' not in summary and 'customers/activity/' not in summary and summary.count('data-account-tab=')==3,
          'single account entry and three primary tabs, no independent activity navigation')
    purchases=fetch('purchases',layout='table')
    check('statement-flat-table' in purchases and 'flat-collections-heading' not in purchases and 'flat-summary-heading' not in purchases and '10,999.75' in purchases,
          'purchases view contains only item table and compact closing balance')
    invoices=fetch('purchases',layout='invoices')
    check(invoices.count('data-document=')==3 and 'data-kind=' not in invoices,'invoice view preserves all original purchase/return groups with no duplicated ledger')
    docs=fetch('purchases',view='documents',kind='sales',type='mixed')
    check(docs.count('data-document=')==1 and 'data-report-total="invoice_total"' in docs and 'data-field="remaining"' in docs,
          'mixed sale document register preserves original amounts and current receivable')
    returns=fetch('purchases',view='documents',kind='returns')
    check(returns.count('data-document=')==1 and 'data-field="original_sale_id"' in returns,'return register links original invoice')
    collect=fetch('collections',channel='bank',search='POS42-WALLET-5000')
    check(collect.count('data-document=')==1 and 'POS42-WALLET-5000' in collect and 'data-field="channel"' in collect,'collection register filters channel and payment reference')
    aging=fetch('aging')
    check('data-aging="undated"' in aging and '10,999.75' in aging,'aging remains accessible within summary')
    legacy=unescape(h.request(f'customers/activity/{cid}?kind=collections&channel=bank&search=POS42-WALLET-5000'))
    check('data-account-tab="collections"' in legacy and legacy.count('data-document=')==1,'legacy activity URL opens same canonical filtered workspace')
    prior=h.request(path+'?'+urlencode({'tab':'summary','from':str(yesterday),'to':str(yesterday)}))
    check('20,000.00' in prior and str(yesterday) in prior,'historical period summary unchanged')
    records=data('collections',channel='bank',search='POS42-WALLET-5000')
    check(records['scope']=='report' and len(records['report']['rows'])==1 and records['report']['rows'][0][-1]=='5,000.00'
          and records['ledger'] is None and records['details'] is None,'native report PDF honors exactly selected filtered receipts')
    all_detail=data('collections','details',channel='bank')
    check(len(all_detail['details']['rows'])==3 and len(all_detail['details']['collections']['rows'])==3,
          'full detailed statement remains independent of filtered receipt report scope')
    for kind,filters in [('collections',{'channel':'bank','search':'POS42-WALLET-5000'}),('purchases',{'view':'documents','kind':'returns'}),('aging',{})]:
        report=data(kind,**filters)
        file=out/(kind+'-report.pdf')
        run(['node',str(Path(__file__).with_name('pos-statement-pdf-render.cjs')),str(file)],input=json.dumps(report).encode(),check=True)
        logical=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
        check(file.read_bytes().startswith(b'%PDF-') and 'pos.test' not in logical and 'Herd' not in logical,f'{kind}: real independent PDF')
        result=h.http.open(base+'/'+url(kind,format='xlsx',**filters))
        with ZipFile(BytesIO(result.read())) as archive:
            check(archive.testzip() is None and 'rightToLeft="1"' in archive.read('xl/worksheets/sheet1.xml').decode(),f'{kind}: RTL Excel export')
    for suffix in ('?tab=invalid','?tab=purchases&view=documents&kind=aging','?tab=collections&channel=check','?tab=summary&format=pdf-data&scope=report'):
        try:
            h.request(path+suffix)
            raise AssertionError('invalid view accepted')
        except HTTPError as error: check(error.code==400,'invalid workspace selector rejected')
    h.db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
    try:
        for tab in ['summary','purchases','collections','aging']:
            try:
                h.request(url(tab))
                raise AssertionError('ungranted view')
            except HTTPError as error: check(error.code==403,'financial permission required for '+tab)
    finally:
        h.db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES ('reports_sales',1,'office')")
    check(snapshot()==before,'unified reads, filters, reports, print and exports never alter financial records')

with sync_playwright() as app:
    browser=app.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page()
    page.set_default_timeout(15000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') or r.request.url.startswith('blob:') else r.abort())
    page.goto(base+'/login'); page.fill('#input-username','admin'); page.fill('[name=password]','pointofsale'); page.click('#submit-button')
    page.wait_for_url('**/home')
    def responsive(width):
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), ('overflow',width,page.url)
        expect(page.locator('#print-statement')).to_be_visible()
        nav=page.locator('.customer-section-nav')
        assert nav.count()==1 and nav.locator('[data-account-tab]').count()==3
        assert nav.locator('a[aria-current]').count()==1
        switch=nav.locator('.pw-switch')
        if switch.is_visible():
            assert switch.bounding_box()['height']>=44
        else:
            assert nav.locator('[data-account-tab]').first.bounding_box()['height']>=44
        assert page.locator('.pos-breadcrumb [aria-current=page]').count()==1
    def choose(selector):
        link=page.locator(selector)
        if not link.is_visible():
            page.locator('.customer-section-nav .pw-switch').click()
        link.click()
    for width in (320,390,768,1280):
        page.set_viewport_size({'width':width,'height':850})
        assert page.goto(base+'/'+url('summary',range='period',**{'from':str(today),'to':str(today)})).ok
        responsive(width)
        expect(page.locator('#closing-balance')).to_be_visible()
        if width in (320,1280):
            expect(page.locator('.account-custom-period')).not_to_have_attribute('open','')
            page.locator('.account-custom-period summary').click()
            page.locator('.statement-date-form input[name=from]').fill(str(today))
            page.locator('.statement-date-form input[name=to]').fill(str(today))
            page.locator('.statement-date-form button').click()
            responsive(width)
        # Date remains selected across each tab and subview.
        for selector in ['[data-account-tab=purchases]','[data-account-view=invoices]','[data-account-view=documents]','[data-report-kind=returns]','[data-account-tab=collections]']:
            choose(selector)
            page.wait_for_load_state('load')
            assert parse_qs(urlsplit(page.url).query)['from']==[str(today)] and parse_qs(urlsplit(page.url).query)['to']==[str(today)]
            responsive(width)
            if selector=='[data-account-tab=purchases]' and width in (320,1280):
                page.locator('.statement-flat-options summary').click()
                page.locator('input[value=tax]').check()
                page.locator('input[value=quantity]').uncheck()
                page.locator('.statement-flat-tools button[type=submit]').click()
                assert parse_qs(urlsplit(page.url).query)['tab']==['purchases']
                expect(page.locator('td[data-field=tax]').first).to_be_visible()
                assert page.locator('td[data-field=quantity]').count()==0
                responsive(width)
        page.select_option('select[name=channel]','bank'); page.fill('input[type=search][name=search]','POS42-WALLET-5000')
        page.locator('.account-report-filter button').click()
        expect(page.locator('[data-document]')).to_have_count(1)
        expect(page.get_by_text('POS42-WALLET-5000',exact=True)).to_be_visible()
        responsive(width)
        page.screenshot(path=str(out/f'collections-{width}.png'),full_page=True)
        page.locator('#print-statement').click()
        expect(page.locator('[name=scope][value=report]')).to_be_checked()
        with page.expect_response(lambda r:'format=pdf-data' in r.url and 'scope=report' in r.url) as response:
            page.locator('#statement-pdf-generate').click()
        assert len(response.value.json()['report']['rows'])==1
        expect(page.locator('#statement-pdf-download')).to_be_visible()
        page.locator('#statement-pdf-close').click()
        choose('[data-account-tab=summary]')
        responsive(width)
        page.screenshot(path=str(out/f'summary-{width}.png'),full_page=True)
        h.check(True,f'{width}px: tabs, period continuity, filtered receipts, PDF and scroll')
    browser.close()
check(snapshot()==before,'browser navigation never changes stock or balances')
