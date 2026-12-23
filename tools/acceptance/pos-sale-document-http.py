#!/usr/bin/env python3
"""A4 sales document integration: disposable loopback fixture; never sends email."""
import json, os, re
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect
from subprocess import run

f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, scalar, full, mixed, cid, checksums=(f[k] for k in ('h','scalar','full','mixed','cid','checksums'))
assert urlsplit(h.base).hostname in ('127.0.0.1','localhost') and re.fullmatch(r'pos_.*test.*',h.schema)
def model(body):
    match=re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>',body,re.S)
    if not match:
        # Keep diagnostics in the disposable local fixture, never send the HTML externally.
        failure=Path('/tmp/pos-final-sales-document-failure.html')
        failure.write_text(body)
        hints=re.findall(r'class="[^"]*(?:alert-danger|alert-warning)[^"]*"[^>]*>(.*?)</(?:div|p)>',body,re.S)
        raise AssertionError('missing A4 document model; response saved locally: ' + str(failure) + ' | ' + ' '.join(re.sub(r'<[^>]*>',' ',x).strip()[:400] for x in hints))
    value=json.loads(match[1]);assert value and value['paper']=='a4' and value['rtl']
    assert 'data-receipt-paper' not in body
    return value
def amounts(doc):
    return {key:val for s in doc['sections'] if s['type']=='summary' for key,val in s['values']}
baseline=checksums()
for sale_id,paid,due in [(full,0,30000),(mixed,5000,15000)]:
    doc=model(h.request(f'sales/invoice/{sale_id}'))
    pairs=amounts(doc)
    h.check(h.money(pairs['المدفوع'])==paid and h.money(pairs['المتبقي على الحساب'])==due,
            'A4 invoice reports original payment and debt after later collections')
h.check(checksums()==baseline,'historical invoices are read-only')
# Open an unfinished cart and reprint to ensure the register survives.
before=h.post('sales/add',{'item':'2000000000039'},h.request('sales'))
line=re.search(r'id="cart_(\d+)"',before)
h.check(bool(line),'unfinished register before historical print')
model(h.request(f'sales/invoice/{mixed}'))
h.check(bool(re.search(r'id="cart_(\d+)"',h.request('sales'))),'historical invoice preserves unfinished register')
h.post('sales/cancel',{},h.request('sales'))
config=h.request('config')
options=h.fdata(config,'invoice_config_form')
options.update(invoice_enable='invoice_enable',work_order_enable='work_order_enable',invoice_type='tax_invoice')
h.json_ok(h.post('config/saveInvoice/',options,config),'enable tax invoice and work-order settings')
tax=model(h.request(f'sales/invoice/{mixed}'))
h.check(tax['title']!=doc['title'] and h.money(amounts(tax)['المتبقي على الحساب'])==15000,'tax invoice uses native model with original debt')
drafts={}
for name,mode,kind in [('quote','sale_quote',3),('work-order','sale_work_order',2)]:
    page=h.post('sales/changeMode',{'mode':mode},h.request('sales'))
    page=h.post('sales/selectCustomer',{'customer':cid},page)
    page=h.post('sales/add',{'item':'2000000000039'},page)
    form=h.fdata(page,'buttons_form')
    for key in ['checkout_intent','checkout_amount','checkout_method','checkout_review']:form.pop(key,None)
    data=model(h.post('sales/complete',form,page))
    document_id=int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE sale_type={kind}'))
    h.check(int(scalar(f'SELECT sale_status FROM T_sales WHERE sale_id={document_id}'))==1,'draft type remains suspended')
    history=h.request(f'sales/invoice/{document_id}')
    historical=model(history)
    h.check(historical['title']==data['title'],'historical draft retains document type')
    h.check('discard_quote_button' not in history and 'discard_work_order_button' not in history,'historical draft does not target current register discard')
    if kind==2:h.check(len(data['sections'][1]['columns'])<=4 and data['currency']=='','unpriced work order does not leak prices')
    drafts[name]=document_id
out=Path('/tmp/pos-final-sales-documents');out.mkdir(exist_ok=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True)
    page.set_default_timeout(20000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((h.base+'/','blob:','data:')) else r.abort())
    page.add_init_script("window.print=()=>{throw new Error('legacy window.print called')};")
    page.goto(h.base+'/login');page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    page.goto(h.base+f'/sales/invoice/{mixed}')
    expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true',timeout=30000)
    h.check(page.locator('[data-receipt-pdf-preview] canvas').count()>0,'A4 screen preview uses exactly the generated PDF')
    download=page.locator('[data-receipt-download]')
    expect(download).to_have_attribute('href',re.compile(r'^blob:'))
    with page.expect_download() as ev: download.click()
    file=out/'invoice.pdf';ev.value.save_as(str(file))
    text=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
    assert '15,000' in text or '15000' in text
    assert h.base not in text
    h.check(file.read_bytes().startswith(b'%PDF-'),'downloaded native invoice PDF with correct debt and no browser URL')
    for name,id in drafts.items():
        page.goto(h.base+f'/sales/invoice/{id}')
        expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true',timeout=30000)
        with page.expect_download() as ev: page.locator('[data-receipt-download]').click()
        file=out/(name+'.pdf');ev.value.save_as(str(file))
        h.check(file.read_bytes().startswith(b'%PDF-'),'downloaded native '+name+' PDF from historical route')
    browser.close()
