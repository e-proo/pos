#!/usr/bin/env python3
"""Compare actual section title/tab geometry, labels and transitions in a synthetic POS lab."""
import os
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

h=run_path(str(Path(__file__).with_name('pos-phase1.py')))
base,db,schema=h['base'],h['db'],h['schema']
assert __debug__ and urlsplit(base).hostname=='127.0.0.1' and schema.startswith('pos40_workspace_') and schema.endswith('_test')
assert db('SELECT DATABASE()')==[[schema]]
ledger='CHECKSUM TABLE T_purchase_supplier_payments,T_purchase_supplier_terms,T_purchase_currency_invoices,T_customer_receivables,T_sales,T_inventory'
before=db(ledger)
supplier=db('SELECT person_id FROM T_suppliers WHERE deleted=0 LIMIT 1')[0][0]
families = [
    ('items','الأصناف','items',['items','negative','pricing','rates','controls']),
    ('receiving','استلام الأصناف','receivings',['register','quick']),
    ('suppliers','الموردين','suppliers',['supplier_directory','payables']),
    ('customers','العملاء','customers',['directory','receivables','queue']),
    ('cash_drawers','الصناديق والورديات','cash_drawers',['today','history']),
]
out=Path(os.environ.get('POS_SHELL_OUTPUT','/tmp/pos99-shell'));out.mkdir(parents=True,exist_ok=True)
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    for width in (320,390,1280,1920):
        ctx=browser.new_context(viewport={'width':width,'height':900},service_workers='block')
        errors=[]
        p=ctx.new_page()
        p.route('**/*',lambda r:r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
        p.on('pageerror',lambda e:errors.append(str(e)))
        p.goto(base+'/login');p.fill('#input-username',os.environ['POS_TEST_USERNAME']);p.fill('[name=password]',os.environ['POS_TEST_PASSWORD']);p.click('#submit-button');p.wait_for_url('**/home')
        def visit(path):
            r=p.goto(base+'/'+path);assert r.ok,(path,r.status)
            assert '/no_access' not in p.url,(path,p.url)
            p.evaluate('document.fonts.ready')
            assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),(width,path,p.evaluate('document.documentElement.scrollWidth'))
        for family,title,path,keys in families:
            visit(path);baseline=None
            for i,key in enumerate(keys):
                shell=p.locator('.pos-section-header[data-pos-section="'+family+'"]')
                expect(shell).to_have_count(1)
                if i:
                    attr='data-receiving-section' if family in ('items','receiving','suppliers') else 'data-pos-destination'
                    link=shell.locator('a['+attr+'="'+key+'"]')
                    if not link.is_visible(): shell.locator('.pw-switch').click()
                    link.click();p.wait_for_load_state('load')
                    p.evaluate('document.fonts.ready')
                expect(shell.locator('h1')).to_have_text(title)
                expect(shell).to_have_attribute('data-pos-subsection',key)
                assert shell.locator('.pos-section-nav a[aria-current=page]').count()==1
                assert shell.locator('.pos-section-nav a').count()==len(keys),(family,key)
                labels=shell.locator('.pos-section-nav a').all_text_contents()
                metrics=shell.evaluate("""el=>{const r=el.getBoundingClientRect(),t=el.querySelector('h1').getBoundingClientRect(),n=el.querySelector('.pos-section-nav').getBoundingClientRect();return {shell:[r.x,r.y,r.width],title:[t.y,t.height],nav:[n.y,n.height,n.width]}}""")
                if baseline is None: baseline=(metrics,labels)
                else:
                    assert labels==baseline[1],(family,key,labels,baseline[1])
                    for name in metrics:
                        assert all(abs(a-b)<=1.1 for a,b in zip(metrics[name],baseline[0][name])),(width,family,key,metrics,baseline[0])
                assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),(width,family,key)
                if family=='items' and width in (390,1280):
                    shell.screenshot(path=str(out/f'{width}-{key}.png'))
            print(f'PASS {width}px same title, tabs, alignment and actual navigation: {family}',flush=True)
        # Same canonical report workspace, even when an aggregate report filters one supplier.
        for path in ('reports','reports?group=finance','purchase-supplier-reports','purchase-supplier-reports?supplier_id='+supplier):
            visit(path)
            expect(p.locator('#rw-sidebar')).to_have_count(1)
            expect(p.locator('.pos-section-header[data-pos-section=reports] h1')).to_have_text('التقارير')
        visit('purchase-supplier-reports?supplier_id='+supplier+'&workspace=supplier')
        expect(p.locator('.pos-section-header[data-pos-section=suppliers] h1')).to_have_text('الموردين')
        expect(p.locator('#supplier-profile-destinations [aria-current=page]')).to_have_count(1)
        # Check remaining management roots without forcing checkout into a cumbersome shell.
        if width in (390,1280):
            for path in ('office','config','employees','attributes','item_kits','expenses','expenses_categories','giftcards','cashups/history','office/payment-methods','office/print-settings','office/pricing-settings','items/inventoryDeficitPeriods'):
                visit(path)
                expect(p.locator('.pos-section-header')).to_have_count(1)
                assert p.locator('.pos-section-header h1').inner_text().strip()
            # Optional modules are inspected when enabled; disabled modules must stay inaccessible.
            for path in ('taxes','messages'):
                visit('home')
                enabled=p.locator('.pos-app-menu a[href$="/'+path+'"]').count()>0
                if enabled:
                    visit(path)
                    expect(p.locator('.pos-section-header')).to_have_count(1)
                else:
                    p.goto(base+'/'+path)
                    assert '/no_access' in p.url,(path,p.url)
            visit('sales');expect(p.locator('.pos-app-header')).to_have_count(1)
            assert p.locator('.pos-section-header').count()==0,'Cashier layout must remain compact'
        assert not errors,errors
        print(f'PASS {width}px report context, supplier account, other management roots and cashier',flush=True)
        ctx.close()
    browser.close()
assert db(ledger)==before
print('PASS unchanged financial and inventory ledgers',flush=True)
