#!/usr/bin/env python3
"""Real table/chart/label exports, using a disposable HTTP and DB fixture."""
import json, os, zipfile, re
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright
from urllib.parse import urlsplit
from xml.etree import ElementTree as E
f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, today, scalar=f['h'],f['today'],f['scalar']
out=Path('/tmp/pos-grid-output');out.mkdir(exist_ok=True)
def save(page, locator, name):
    with page.expect_download(timeout=30000) as download:
        locator.click()
    path=out/name
    download.value.save_as(str(path))
    return path
def excel(path):
    with zipfile.ZipFile(path) as z:
        assert z.testzip() is None
        return '\n'.join(z.read(n).decode() for n in z.namelist() if n.endswith('.xml'))
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True, viewport={'width':1280,'height':900})
    page.on('pageerror',lambda e:print('BROWSER ERROR:',e,flush=True))
    page.route('**/*',lambda r:r.continue_() if urlsplit(r.request.url).hostname in ('127.0.0.1','localhost') else r.abort())
    page.goto(h.base+'/login')
    page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    page.goto(h.base+'/items')
    page.wait_for_function("window.posGridExport && document.querySelector('.export [data-type=pdf]')")
    page.locator('.export button').first.click()
    page.locator('.export [data-type=pdf]').first.click()
    page.locator('#pos-grid-export-generate').click()
    page.locator('#pos-grid-export-download').wait_for(state='visible',timeout=30000)
    pdf=save(page,page.locator('#pos-grid-export-download'),'items.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'items use real shared PDF')
    page.locator('#pos-grid-export-close').click()
    page.locator('.export button').first.click()
    x=save(page,page.locator('.export [data-type=excel]').first,'items.xlsx')
    xml=excel(x);h.check('rightToLeft="1"' in xml and 'Fixture' in xml,'items use real RTL Excel with data')
    page.goto(h.base+'/customers')
    page.wait_for_function("window.posGridExport && document.querySelector('.export [data-type=excel]')")
    page.locator('.export button').first.click()
    x=save(page,page.locator('.export [data-type=excel]').first,'customers.xlsx')
    h.check('POS42Reconciliation' in excel(x),'customer directory uses native Excel')
    page.goto(h.base+'/purchase-fx')
    page.wait_for_function("window.posGridExport")
    page.locator('.pos-grid-export-menu summary').first.click()
    x=save(page,page.locator('[data-grid-format=xlsx]').first,'fx.xlsx')
    h.check('YER' in excel(x),'exchange rates export from administrative grid')
    page.goto(h.base+f'/reports/graphical_summary_sales/{today}/{today}/complete/all/0')
    page.locator('#graphical-excel').wait_for()
    x=save(page,page.locator('#graphical-excel'),'graph.xlsx')
    h.check('rightToLeft="1"' in excel(x),'graphical report exports native Arabic Excel')
    item=scalar("SELECT item_id FROM T_items WHERE item_number='2000000000015'")
    page.locator('#graphical-print-launch').click()
    page.locator('#graphical-print-generate').click()
    page.locator('#graphical-print-download').wait_for(state='visible',timeout=30000)
    pdf=save(page,page.locator('#graphical-print-download'),'graph.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'graphical report renders vector PDF')
    page.goto(h.base+f'/items/generateBarcodes/{item}')
    page.wait_for_function("document.querySelector('[data-download]')?.href.startsWith('blob:')",timeout=30000)
    pdf=save(page,page.locator('[data-download]'),'labels.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'item barcode route renders actual PDF')
    browser.close()
print('UNIFIED EXPORT ACCEPTANCE COMPLETE')
