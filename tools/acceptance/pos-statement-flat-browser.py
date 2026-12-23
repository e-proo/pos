#!/usr/bin/env python3
"""Responsive statement acceptance; run against a fresh disposable POS schema."""
import os,re,importlib.util
from urllib.parse import urlsplit
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect

# Optional resume for the exact populated disposable fixture after an interrupted
# browser run; all write-producing acceptance checks run by default.
if os.environ.get('POS_FLAT_CUSTOMER_ID'):
    spec=importlib.util.spec_from_file_location('acceptance',Path(__file__).with_name('pos-phase1.py'))
    h=importlib.util.module_from_spec(spec); spec.loader.exec_module(h)
    assert urlsplit(h.base).hostname in {'127.0.0.1','localhost'} and re.fullmatch(r'pos_[a-z0-9_]*test[a-z0-9_]*',h.schema)
    assert h.db('SELECT DATABASE()')==[[h.schema]]
    cid=int(os.environ['POS_FLAT_CUSTOMER_ID'])
else:
    f=run_path(str(Path(__file__).with_name('pos-statement-pdf.py')))
    h,cid=f['h'],f['cid']
base=h.base
out=Path(os.environ.get('POS_FLAT_BROWSER_OUTPUT','/tmp/pos-flat-browser'))
out.mkdir(parents=True,exist_ok=True)
url=f'{base}/customers/statementPrint/{cid}?range=all&items=1&layout=table'
with sync_playwright() as app:
    browser=app.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'], args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page()
    page.set_default_timeout(10000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') or r.request.url.startswith('blob:') else r.abort())
    page.goto(base+'/login')
    page.fill('#input-username','admin')
    page.fill('[name=password]','pointofsale')
    page.click('#submit-button')
    page.wait_for_url('**/home')
    for width in [320,390,768,1280]:
        page.set_viewport_size({'width':width,'height':840})
        assert page.goto(url).ok
        expect(page.locator('.statement-flat-table tbody tr')).to_have_count(3)
        expect(page.locator('#closing-balance')).to_be_visible()
        assert page.locator('.statement-flat .statement-totals dd bdi').evaluate_all('(els) => els.every(el => el.getClientRects().length === 1)'), ('split money',width)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), ('overflow',width)
        assert page.locator('.statement-flat-table tbody tr').first.evaluate('(el) => getComputedStyle(el).display') == ('grid' if width<768 else 'table-row')
        assert page.locator('#print-statement').bounding_box()['height'] >= 44
        page.locator('#flat-summary-heading').scroll_into_view_if_needed()
        expect(page.locator('#flat-summary-heading')).to_be_in_viewport()
        page.locator('#flat-items-heading').scroll_into_view_if_needed()
        page.locator('.statement-flat-options summary').click()
        expect(page.locator('.statement-flat-options-body')).to_be_visible()
        page.locator('input[value=tax]').check()
        page.locator('input[value=quantity]').uncheck()
        page.locator('.statement-flat-tools button[type=submit]').click()
        expect(page.locator('td[data-field=tax]').first).to_be_visible()
        assert page.locator('td[data-field=quantity]').count()==0
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), ('filtered overflow',width)
        from io import BytesIO
        from zipfile import ZipFile
        export=page.locator('.statement-export-excel').get_attribute('href')
        result=page.request.get(export)
        assert result.ok
        with ZipFile(BytesIO(result.body())) as archive:
            sheet=archive.read('xl/worksheets/sheet1.xml').decode()
            assert 'rightToLeft="1"' in sheet and 'الضريبة' in sheet and 'رقم الفاتورة' in sheet and 'الكمية' not in sheet
        page.locator('#print-statement').click()
        expect(page.locator('#statement-pdf-dialog')).to_be_visible()
        expect(page.locator('[name=scope][value=details]')).to_be_checked()
        with page.expect_response(lambda r:'format=pdf-data' in r.url and 'scope=details' in r.url) as response:
            page.locator('#statement-pdf-generate').click()
        data=response.value.json()
        assert 'tax' in data['details']['fields'] and 'invoice' not in data['details']['fields'] and 'quantity' not in data['details']['fields']
        expect(page.locator('#statement-pdf-download')).to_be_visible(timeout=15000)
        page.locator('#statement-pdf-close').click()
        page.locator('#flat-items-heading').scroll_into_view_if_needed()
        page.screenshot(path=str(out/f'flat-{width}.png'),full_page=True)
        h.check(True,f'{width}px: no page overflow, natural scroll, selected columns and PDF dialog')
    browser.close()
