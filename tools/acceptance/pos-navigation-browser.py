#!/usr/bin/env python3
"""Read-only navigation acceptance against a seeded disposable loopback schema."""
import os
import re
from pathlib import Path
from runpy import run_path
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, db, schema = h['base'], h['db'], h['schema']
assert __debug__ and urlsplit(base).hostname in ('127.0.0.1', 'localhost')
assert schema.startswith('pos40_workspace_') and schema.endswith('_test') and db('SELECT DATABASE()') == [[schema]]
cid = db("SELECT person_id FROM T_people JOIN T_customer_receivables ON person_id=customer_id WHERE UPPER(first_name)='TEST-P1' LIMIT 1")[0][0]
ledger = 'CHECKSUM TABLE T_customer_receivables,T_customer_collection_receipts,T_sales,T_inventory'
before = db(ledger)
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'], args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    smoke = os.environ.get('POS_NAV_SMOKE_ONLY') == '1'
    review = os.environ.get('POS_NAV_REVIEW_ONLY') == '1'
    for width in ((390, 1280) if smoke or review else (320, 390, 768, 1280)):
        ctx = browser.new_context(viewport={'width':width,'height':900}, service_workers='block')
        errors = []
        page = ctx.new_page()
        page.route('**/*', lambda r:r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
        page.on('pageerror', lambda e: errors.append(str(e)))
        page.goto(base+'/login')
        page.fill('#input-username', os.environ.get('POS_TEST_USERNAME','admin'))
        page.fill('[name=password]', os.environ['POS_TEST_PASSWORD'])
        page.click('#submit-button')
        page.wait_for_url('**/home')
        def visit(path):
            assert page.goto(base+'/'+path).ok, path
            assert '/no_access' not in page.url, page.url
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'), (width,path)
        def choose(selector):
            link=page.locator(selector)
            if not link.is_visible():
                page.locator('.customer-section-nav .pw-switch').click()
            link.click()
            page.wait_for_load_state('load')
        if smoke:
            for path in ('office/payment-methods','office/print-settings','office/pricing-settings','items/inventoryDeficitPeriods','cash_drawers?tab=history'):
                visit(path)
                expect(page.locator('.pos-breadcrumb [aria-current=page]')).to_have_count(1)
            assert not errors,errors
            print(f'PASS {width}px: administration, stock history and cash history breadcrumbs',flush=True)
            ctx.close()
            continue
        visit('customers/statementPrint/'+cid+'?tab=summary&range=all')
        expect(page.locator('.customer-section-nav')).to_have_count(1)
        expect(page.locator('.pos-breadcrumb [aria-current=page]')).to_have_count(1)
        for kind in ('purchases','collections','summary'):
            choose('[data-account-tab='+kind+']')
            query=parse_qs(urlsplit(page.url).query)
            assert query['tab']==[kind] and query['range']==['all'], (kind,query)
            expect(page.locator('.customer-section-nav [aria-current=page]')).to_have_count(1)
            assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        visit('customers/receivables?filter=all&sort=name&q=Test-P1')
        page.locator('tr[data-customer-id="'+cid+'"] th a').first.click()
        back=page.locator('#customer-destinations [data-customer-origin]')
        expect(back).to_have_attribute("href", re.compile("q=Test-P1"))
        assert parse_qs(urlsplit(back.get_attribute('href')).query)['q']==['Test-P1']
        choose('#customer-destinations [data-customer-origin]')
        assert 'q=Test-P1' in page.url
        for path, active in (('receivings','receivings'),('quick_receipts','receivings'),('purchase-fx','purchase-fx'),('supplier-payables','supplier-payables'),('reports','reports'),('reports?group=inventory&period=week','reports'),('sales','sales'),('items','items'),('suppliers','suppliers')):
            visit(path)
            menu=page.locator('.pos-app-menu ul a')
            routes=menu.evaluate_all('els=>els.map(a=>new URL(a.href).pathname)')
            assert len(routes)==len(set(routes))
            expect(page.locator('.pos-app-menu .pos-nav-group-title').first).to_have_count(1)
            assert page.locator('.pos-app-menu a[aria-current=page]').get_attribute('href').endswith('/'+active), (path, active)
        visit('receivings')
        assert set(page.locator('.recv-section-nav [data-receiving-section]').evaluate_all('els=>els.map(e=>e.dataset.receivingSection)')) <= {'register','quick','history'}
        visit('items')
        assert page.locator('[data-receiving-section=pricing]').count()==1
        visit('reports?group=finance')
        expect(page.locator('.rw-report-card[href*="/purchase-supplier-reports"]')).to_be_visible()
        supplier=db('SELECT person_id FROM T_suppliers WHERE deleted=0 LIMIT 1')[0][0]
        visit('suppliers')
        company=db('SELECT company_name FROM T_suppliers WHERE person_id='+supplier)[0][0]
        search=page.locator('.fixed-table-toolbar .search input')
        expect(search).to_be_visible()
        with page.expect_response(lambda r: '/suppliers/search?' in r.url):
            search.fill(company)
            search.press('Tab')
        profile=page.locator('#table a[href$="/suppliers/profile/'+supplier+'"]')
        expect(profile).to_be_visible()
        profile.click()
        page.wait_for_load_state('load')
        back=page.locator('[data-pos-directory-return=suppliers]')
        expect(back).to_have_attribute('href', re.compile(r'\?q='))
        assert parse_qs(urlsplit(back.get_attribute('href')).query)['q']==[company]
        if review:
            page.evaluate('document.fonts.ready')
            page.screenshot(path=f'/tmp/pos98-final-supplier-{width}.png')
        links=page.locator('#supplier-profile-destinations')
        expect(links).to_have_count(1)
        payables=links.locator('a[href*="supplier-payables"]')
        if not payables.is_visible(): page.locator('.supplier-section-nav .pw-switch').click()
        payables.click()
        page.wait_for_load_state('load')
        assert parse_qs(urlsplit(page.url).query)['supplier']==[supplier]
        expect(page.locator('#supplier-profile-destinations')).to_have_count(1)
        statement=page.locator('#supplier-profile-destinations a[href*="purchase-supplier-reports"]')
        if not statement.is_visible(): page.locator('.supplier-section-nav .pw-switch').click()
        statement.click()
        page.wait_for_load_state('load')
        assert parse_qs(urlsplit(page.url).query)['supplier_id']==[supplier]
        expect(page.locator('#supplier-profile-destinations')).to_have_count(1)
        back=page.locator('[data-pos-directory-return=suppliers]')
        expect(back).to_have_attribute('href', re.compile(r'\?q='))
        back.click()
        expect(page.locator('.fixed-table-toolbar .search input')).to_have_value(company)
        assert not errors, errors
        print(f'PASS {width}px: grouped header, route owner, account period, return context, reports/receiving/cashier',flush=True)
        ctx.close()
    browser.close()
assert before==db(ledger), 'Navigation must not modify balances or inventory'
print('PASS ledger unchanged',flush=True)
