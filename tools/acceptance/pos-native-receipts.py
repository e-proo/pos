#!/usr/bin/env python3
"""Real receipt PDF acceptance: disposable loopback database only."""
import json, os, re, unicodedata
from pathlib import Path
from runpy import run_path
from decimal import Decimal
from subprocess import run
from urllib.parse import urlsplit
from urllib.error import HTTPError
from playwright.sync_api import sync_playwright, expect

f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, act, scalar, drawer, full, mixed, ret, cid, collect, return_one, checksums = (
    f[k] for k in ('h','act','scalar','drawer','full','mixed','ret','cid','collect','return_one','checksums'))
assert urlsplit(h.base).hostname in ('127.0.0.1','localhost') and re.fullmatch(r'pos_.*test.*',h.schema)
out=Path(os.environ.get('POS_NATIVE_RECEIPTS_OUTPUT','/tmp/pos-native-receipts'));out.mkdir(parents=True,exist_ok=True)
def model(body):
    match=re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>',body,re.S)
    assert match, 'missing native receipt data'
    value=json.loads(match[1])
    assert value and value['version']==1
    return value
def pairs(doc):
    return {key:val for s in doc['sections'] if s['type']=='summary' for key,val in s['values']}
def amount(doc,label): return h.money(pairs(doc)[label])
def check(ok,label): h.check(ok,label)
def sale(id,compact=True):
    return model(h.request(f'sales/receipt/{id}'+('?compact=1' if compact else '')))
def checkout_cash(auto=False):
    h.post('sales/setPrintAfterSale', {'sales_print_after_sale':'true' if auto else 'false'}, h.request('sales'))
    page=h.post('sales/add',{'item':'2000000000015'},h.request('sales'))
    form=h.fdata(page,'buttons_form')
    form.update(checkout_amount='250',checkout_method='cash',checkout_intent='pay')
    result=h.post('sales/complete',form,page)
    return int(scalar('SELECT MAX(sale_id) FROM T_sales')), model(result), result

check(amount(sale(full),'المدفوع')==0 and amount(sale(full),'المتبقي على الحساب')==30000,'later collections do not change original fully credit receipt')
check(amount(sale(mixed),'المدفوع')==5000 and amount(sale(mixed),'المتبقي على الحساب')==15000,'mixed original payment and debt are exact')
debt_return=sale(ret,False)
check(debt_return['title']=='إيصال مرتجع' and amount(debt_return,'تخفيض المديونية')==5000
      and 'النقد المسترد الموثق' not in pairs(debt_return),'linked debt return not shown as cash refund')
check(pairs(debt_return)['الإيصال الأصلي']==f'POS {full}','return preserves original reference')
# Begin a new isolated shift. Test cash overpayment and linked cash refund.
act('open',{'drawer_id':drawer,'opening_cash':'10000'})
# The isolated fixture has an internal description like the user's screenshot.
# It must stay in the catalog and never become part of the customer-facing receipt.
h.db("UPDATE T_items SET name='تجربة - حليب مستورد',description='بيانات تجربة فقط' WHERE item_number='2000000000015'")
receipt_options=h.fdata(h.request('config'),'receipt_config_form')
h.json_ok(h.post('config/saveReceipt/',dict(receipt_options,receipt_show_description='receipt_show_description'),h.request('config')),'enable legacy description option')
cash_id,immediate,_=checkout_cash()
check(immediate['sections'][1]['rows'][0][0]=='تجربة - حليب مستورد' and
      h.db("SELECT description FROM T_items WHERE item_number='2000000000015'")==[['بيانات تجربة فقط']],
      'customer receipt excludes catalog description, catalog remains unchanged')
check(amount(immediate,'المدفوع')==200 and amount(immediate,'الباقي للعميل')==50,'cash completion PDF shows net payment and change')
check(pairs(immediate)==pairs(sale(cash_id)),'cash reprint matches committed completion receipt')
return_one(cash_id)
cash_ret_id=int(scalar('SELECT MAX(sale_id) FROM T_sales'))
cash_return=sale(cash_ret_id,False)
check(cash_return['title']=='إيصال مرتجع' and amount(cash_return,'النقد المسترد الموثق')==200 and 'تخفيض المديونية' not in pairs(cash_return),'linked cash return identifies exact cash refund')
# Account collection with allocations from multiple original debts.
receipt,_=collect(f'collections/account/{cid}',17000,'bank','NATIVE-RECEIPT-BANK')
account_id=int(scalar('SELECT MAX(receipt_id) FROM T_customer_collection_receipts WHERE parent_receipt_id IS NULL'))
account=model(receipt)
check(amount(account,'المبلغ المقبوض')==17000, 'account voucher shows aggregate received amount')
allocation=next(s for s in account['sections'] if s['type']=='table')
check(len(allocation['rows'])>=2 and sum(h.money(row[1]) for row in allocation['rows'])==17000,'account allocation table preserves actual payment distribution')
check(amount(sale(full),'المدفوع')==0 and amount(sale(full),'المتبقي على الحساب')==30000,'later account collection does not rewrite original receipt')
cash_receipt=int(scalar(f'SELECT receipt_id FROM T_customer_collection_receipts WHERE sale_id={full} AND parent_receipt_id IS NULL ORDER BY receipt_id LIMIT 1'))
bank_receipt=int(scalar("SELECT receipt_id FROM T_customer_collection_receipts WHERE reference_code='POS42-WALLET-5000' LIMIT 1"))
auto_id,auto_document,auto_html=checkout_cash(True)
check('data-auto="1"' in auto_html and amount(auto_document,'المدفوع')==200, 'automatic download follows a committed sale')
check('data-auto="0"' in h.request(f'sales/receipt/{auto_id}?compact=1'), 'reprinting does not auto-download again')
h.post('sales/setPrintAfterSale',{'sales_print_after_sale':'false'},h.request('sales'))
# Inspect each legacy template without altering financial data.
config=h.request('config')
receipt_options=h.fdata(config,'receipt_config_form')
old_template=receipt_options['receipt_template']
h.json_ok(h.post('config/saveReceipt/',dict(receipt_options,receipt_template='receipt_short',pos_receipt_paper='thermal-80'),config),'select short receipt template')
short_html=h.request(f'sales/receipt/{cash_id}')
short_model=model(short_html)
check(short_model['paper']=='thermal-80' and any(s['type']=='table' and len(s['columns'])==3 for s in short_model['sections']) and any(s['type']=='barcode' for s in short_model['sections']), 'short receipt retains three columns and original reference barcode')
h.json_ok(h.post('config/saveReceipt/',dict(receipt_options,receipt_template=old_template),h.request('config')),'restore receipt template')
# The Office decides the sale/return paper and ordinary reprints never expose a size dropdown.
check(sale(cash_id)['paper']=='thermal-58' and sale(cash_ret_id,False)['paper']=='thermal-58','default 58mm covers both sales and returns')
check(sale(cash_id)['logo']=='' and sale(cash_ret_id,False)['logo']=='','customer receipts contain no store logo')
paper_html={}
for size in ['thermal-80','a4','thermal-58']:
    receipt_settings=h.fdata(h.request('config'),'receipt_config_form')
    h.json_ok(h.post('config/saveReceipt/',dict(receipt_settings,pos_receipt_paper=size),h.request('config')),'save paper '+size)
    check(sale(cash_id)['paper']==size and sale(cash_ret_id,False)['paper']==size,'Office paper applies to sales and returns: '+size)
    paper_html[size]=h.request(f'sales/receipt/{cash_id}?compact=1')
try:
    h.post('config/saveReceipt/',dict(h.fdata(h.request('config'),'receipt_config_form'),pos_receipt_paper='unknown'),h.request('config'))
    raise AssertionError('unknown paper accepted')
except HTTPError as exc:
    check(exc.code==422 and sale(cash_id)['paper']=='thermal-58','invalid paper is rejected without altering the stored setting')
info_page=h.request('config')
info_fields=h.fdata(info_page,'info_config_form')
for policy,expected in [('لا',''),('يمكن الاسترجاع خلال يوم واحد','يمكن الاسترجاع خلال يوم واحد'),('','')]:
    h.json_ok(h.post('config/saveInfo',dict(info_fields,return_policy=policy),h.request('config')),'save optional return policy')
    body=h.request(f'sales/receipt/{cash_id}?compact=1')
    texts=[s['text'] for s in model(body)['sections'] if s['type']=='text']
    check(texts==([expected] if expected else []),'only meaningful return policy appears on receipt')
baseline=checksums()
routes={
    'cash':f'sales/receipt/{cash_id}?compact=1','credit':f'sales/receipt/{full}?compact=1',
    'mixed':f'sales/receipt/{mixed}?compact=1','debt-return':f'sales/receipt/{ret}',
    'cash-return':f'sales/receipt/{cash_ret_id}','collection-cash':f'collections/receipt/{cash_receipt}',
    'collection-bank':f'collections/receipt/{bank_receipt}','collection-account':f'collections/receipt/{account_id}',
}
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True)
    page.set_default_timeout(20000)
    errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((h.base+'/','blob:','data:')) else r.abort())
    page.add_init_script("window.print=()=>{throw new Error('browser page print called')};")
    page.goto(h.base+'/login');page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    def download(name):
        link=page.locator('[data-receipt-download]')
        expect(link).to_have_attribute('href',re.compile(r'^blob:'))
        with page.expect_download() as event: link.click()
        file=out/(name+'.pdf');event.value.save_as(str(file))
        assert file.read_bytes().startswith(b'%PDF-')
        raw=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
        assert not re.search(r'https?://|Herd|127\.0\.0\.1',text,re.I)
        return text,run(['pdfinfo',str(file)],check=True,capture_output=True).stdout.decode()
    for name,path in routes.items():
        response=page.goto(h.base+'/'+path);assert response.ok,(path,response.status)
        text,info=download(name)
        check('إيصال' in text or 'سند قبض' in text, name+' native Arabic PDF, no browser URL')
        if name in ('cash','credit','mixed','debt-return','cash-return'):
            expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true')
            # The PDF preview is a raster of the exact downloaded Blob, not an independent HTML layout.
            preview=page.locator('[data-receipt-pdf-preview] canvas')
            pages=int(re.search(r'^Pages:\s+(\d+)',info,re.M)[1])
            check(preview.count()==pages and preview.first.evaluate('(c)=>c.width>0 && c.height>0'),name+' exact PDF page preview')
        if name=='cash':
            check('بيانات تجربة فقط' not in text and re.search(r'تجربة\s*-\s*حليب',text) is not None and 'مستورد' in text,'wide item name without internal description')
            check('200' in text and '50' in text and '164.409' in info and 'الكمية' in text,'cash 58mm PDF preserves paid, change and unsplit quantity heading')
            check(page.locator('[data-receipt-paper]').count()==0 and page.locator('[data-receipt-preview] img').count()==0,'sale has no paper selector and no logo in preview')
            check(page.locator('.thermal-items thead th').all_text_contents()==json.loads(page.locator('[data-receipt-model]').text_content())['sections'][1]['columns'],'preview and PDF use identical four column headings')
            images=run(['pdfimages','-list',str(out/(name+'.pdf'))],capture_output=True,text=True,check=True).stdout.splitlines()
            check(len(images)==2,'cash PDF contains no embedded logo image')
        if name=='credit': check('30,000' in text and 'المتبقي' in text,'credit PDF original due')
        if name=='mixed': check('15,000' in text and '5,000' in text,'mixed PDF original amounts')
        if name in ('cash','credit','mixed','debt-return','cash-return'):
            check(re.search(r'^Pages:\s+1$',info,re.M) is not None,name+' uses one natural-length roll page')
        if name=='debt-return': check('تخفيض المديونية' in re.sub(r'\s+', ' ', text) and '5,000' in text,'debt-return PDF is not a cash refund')
        if name=='cash-return': check('النقد المسترد' in re.sub(r'\s+', ' ', text) and '200' in text,'cash-refund PDF')
        if name=='collection-bank': check('POS42-WALLET-5000' in text and '5,000' in text,'bank voucher reference and amount')
        if name=='collection-account':
            check('NATIVE-RECEIPT-BANK' in text and '17,000' in text and 'A4' in info,'account voucher A4 amount and reference')
            for size in ['thermal-58','thermal-80']:
                page.select_option('[data-receipt-paper]',size)
                _,roll=download('account-'+size)
                check(('164.409' if size=='thermal-58' else '226.772') in roll,'voucher can use '+size)
    for size,needle in [('thermal-80','226.772'),('a4','A4')]:
        route=h.base+'/native-office-'+size
        page.route(route,(lambda body:lambda r:r.fulfill(body=body,content_type='text/html'))(paper_html[size]))
        page.goto(route)
        text,info=download('office-'+size)
        expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true')
        check(needle in info and '200' in text and page.locator('[data-receipt-paper]').count()==0,'actual sale PDF and exact preview use Office '+size)
    # Replay only the already committed, authorized HTML in the same local
    # browser origin; the automatic PDF action must never re-submit the sale.
    page.route(h.base+'/native-auto-fixture',lambda route:route.fulfill(body=auto_html,content_type='text/html'))
    with page.expect_download(timeout=20000) as auto_event:
        page.goto(h.base+'/native-auto-fixture')
    auto_event.value.save_as(str(out/'auto.pdf'))
    check((out/'auto.pdf').read_bytes().startswith(b'%PDF-') and page.url.endswith('/native-auto-fixture'),'automatic download creates a PDF and leaves the completed receipt visible')
    page.route(h.base+'/native-short-fixture',lambda route:route.fulfill(body=short_html,content_type='text/html'))
    page.goto(h.base+'/native-short-fixture')
    text,info=download('short')
    check('POS '+str(cash_id) in text and '226.772' in info,'short receipt produces native 80mm PDF')
    for width in (320,390,1280):
        page.set_viewport_size({'width':width,'height':820})
        page.goto(h.base+'/'+routes['cash'])
        expect(page.locator('#show_print_button')).to_have_attribute('href',re.compile(r'^blob:'))
        expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true')
        assert page.locator('#show_print_button').bounding_box()['height']>=44
        assert page.locator('[data-pos-native-receipt]').bounding_box()['width']<=width+1
        assert page.locator('#show_sales_button').bounding_box()['height']==page.locator('#show_print_button').bounding_box()['height']
        assert page.locator('.thermal-items').bounding_box()['width']<=width+1
        check(page.locator('[data-receipt-preview]').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1'),'receipt preview fits viewport')
        page.screenshot(path=str(out/f'preview-{width}.png'),full_page=True)
        check(True,f'{width}px receipt download and touch-sized controls')
    assert not errors,errors
    fallback=page
    fallback.route('**/js/vendor/pdfjs/pdf.min.js',lambda r:r.abort())
    fallback.goto(h.base+'/'+routes['cash'])
    expect(fallback.locator('[data-receipt-download]')).to_have_attribute('href',re.compile(r'^blob:'))
    expect(fallback.locator('[data-receipt-status]')).to_contain_text('المعاينة النصية')
    check(fallback.locator('[data-receipt-text-preview]').is_visible(),'if preview fails, readable fallback and original PDF remain available')
    browser.close()
# Existing authorization boundary remains: cashier gets the completed sale
# response, but no unrestricted history or collection data.
f['fixture']['switch']('cashier_a')
try:
    blocked=h.request(f'sales/receipt/{cash_ret_id}')
    assert 'data-receipt-model' not in blocked
except HTTPError as exc:
    assert exc.code in (401,403)
check(True,'cashier cannot read unrestricted historical receipt PDF data')
try:
    h.request(f'collections/receipt/{account_id}')
    raise AssertionError('unauthorized collection receipt')
except HTTPError as exc:
    assert exc.code==403
check(True,'cashier cannot read collection receipt PDF')
f['fixture']['switch']('admin')
check(checksums()==baseline,'preview, PDF generation, paper changes and reprint do not write sales, debt or stock')
print('Native receipt acceptance finished.',flush=True)
