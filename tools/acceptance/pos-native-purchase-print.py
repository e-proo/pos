#!/usr/bin/env python3
"""Actual native PDF purchase/receiving and supplier voucher acceptance on a disposable schema."""
import json, os, re, unicodedata, uuid
from pathlib import Path
from runpy import run_path
from subprocess import run
from urllib.error import HTTPError
from decimal import Decimal
from playwright.sync_api import sync_playwright, expect

f=run_path(str(Path(__file__).with_name('pos-32-invoices.py')))
h=f['h'];db,get,post,check,invoice,quick,qsend=(f[k] for k in ('db','get','post','check','invoice','quick','qsend'))
assert h['urlsplit'](h['base']).hostname=='127.0.0.1' and re.fullmatch(r'pos\w*acceptance\w*',h['schema'])
out=Path(os.environ.get('POS_PURCHASE_PRINT_OUTPUT','/tmp/pos-native-purchases'));out.mkdir(parents=True,exist_ok=True)
def document(html):
    match=re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>',html,re.S)
    assert match,'native purchase model absent'
    value=json.loads(match[1])
    assert value and value['version']==1, 'native purchase projection failed'
    return value
def pairs(doc): return {p[0]:p[1] for s in doc['sections'] if s['type']=='summary' for p in s['values']}
def rows(doc): return [r for s in doc['sections'] if s['type']=='table' for r in s['rows']]
def has(doc,value): return value in json.dumps(doc,ensure_ascii=False)
def route(ref): return f'purchase-invoices/{invoice(ref)[0]}/document'
def receiving(ref): return f'receivings/receipt/{invoice(ref)[-1]}'
def read(path): return document(get(path))
def amount(label,doc,value):
    check(pairs(doc)[label]==value,label+' matches '+value,pairs(doc))
orig=read(receiving('POS32-ACCEPT-100-SAR'))
amount('إجمالي الفاتورة بعملتها الأصلية',orig,'100 SAR')
# Exact grouping is a display preference; verify values numerically and currency unambiguously.
check(pairs(orig)['المكافئ التاريخي بالريال اليمني'].replace(',','')=='41300 YER' and has(orig,'413 YER / SAR'),'later rate change does not alter invoice PDF snapshot')
usd=read(receiving('POS32-USD'))
check(pairs(usd)['إجمالي الفاتورة بعملتها الأصلية']=='33.2 USD' and pairs(usd)['المكافئ التاريخي بالريال اليمني'].replace(',','')=='43160 YER' and any('10%' in row[0] and '0.8 USD' in row[0] and '12'==row[1] for row in rows(usd)), 'USD pack, 10% discount and additional expense appear from stored invoice')
void=read(route('POS32-YER'))
check(void['scopeLabel']=='ملغاة' and has(void,'145 YER'),'void invoice marked cancelled, original retained')
reverse_id=f['rev']['reversal_id']
reverse=read(f'receivings/receipt/{reverse_id}')
check(reverse['title']=='عكس استلام أصناف' and pairs(reverse)['القيمة التاريخية المعكوسة']=='-145 YER' and any(r[1]=='-1' and r[-1]=='-145' for r in rows(reverse)),'ordinary reversal prints signed stock and historical values')
quick_void=read(route('POS32-Q-SAR'))
check(quick_void['scopeLabel']=='ملغاة' and len(rows(quick_void))==2 and all('تخصيص ملغى' in row[0] for row in rows(quick_void)) and has(quick_void,'POS32-CR-01'),'full quick invoice void retains both cancelled allocations')
# New posted and draft quick invoices, proving one full document vs per-receiving allocation.
first,second=quick('NPRINT-Q-1'),quick('NPRINT-Q-2')
fields={'invoice_reference':'NPRINT-Q-SAR','invoice_date':f['day'],'base_quantity':'2','net_unit_price':'20',
        'purchase_currency':'SAR','purchase_invoice_total':'100','purchase_charges':'0'}
qsend(f'invoice/{first}',fields)
draft=read(route('NPRINT-Q-SAR'))
check(draft['scopeLabel'].startswith('مسودة') and pairs(draft)['القيمة المخصصة من الفاتورة']=='40 SAR' and pairs(draft)['القيمة غير المخصصة من الفاتورة']=='60 SAR','partial quick invoice explicitly marked draft, allocated/unallocated exact')
# Save draft PDF payload for actual renderer before posting the second allocation.
(out/'draft-payload.json').write_text(json.dumps(draft,ensure_ascii=False))
qsend(f'invoice/{second}',dict(fields,net_unit_price='30'))
posted=read(route('NPRINT-Q-SAR'))
check(posted['scopeLabel']=='معتمدة' and len(rows(posted))==2 and {row[-1] for row in rows(posted)}=={'40','60'},'one complete quick invoice combines both receipts exactly once')
quick_doc=read(f'quick_receipts/view/{first}')
check(len(rows(quick_doc))==1 and quick_doc['title']=='مستند استلام سريع' and has(quick_doc,'ليست فاتورة كاملة'),'quick receiving PDF never presents one allocation as complete invoice')
check('purchase-invoices/'+invoice('NPRINT-Q-SAR')[0]+'/document' in get(f'quick_receipts/view/{first}'),'full purchase invoice linked from quick receipt')
# Ensure actual cash and bank settlement, and reversal, preserve original values.
iid=int(invoice('POS32-ACCEPT-100-SAR')[0]);path=f'supplier-payables/invoice/{iid}'
post('cash_drawers/configure',{'name':'NPRINT drawer','employee_id':'1','sale_default':'1','withdraw_default':'1'},get('cash_drawers'))
drawer=int(db('SELECT MAX(id) FROM T_pos_cash_drawers')[0][0])
post('cash_drawers/open',{'drawer_id':drawer,'opening_cash':'50000'},get('cash_drawers'))
post(path+'/open',{'request_key':uuid.uuid4().hex,'due_date':f['day']},get(path))
cash={'request_key':uuid.uuid4().hex,'payment_date':f['day'],'invoice_amount':'40','payment_currency':'YER','payment_amount':'18000','payment_method':'cash','cash_up_id':'','reference':'NPRINT-CASH'}
cash_html=post(path+'/pay',cash,get(path));cash_doc=document(cash_html)
cash_id=int(db(f'SELECT MAX(payment_id) FROM T_purchase_supplier_payments WHERE invoice_id={iid}')[0][0])
check(has(cash_doc,'NPRINT-CASH') and has(cash_doc,'40 SAR') and (has(cash_doc,'18,000 YER') or has(cash_doc,'18000 YER')),'cash supplier voucher includes original allocation and actual YER')
bank=dict(cash,request_key=uuid.uuid4().hex,invoice_amount='60',payment_currency='SAR',payment_amount='60',actual_yer_amount='25200',payment_method='bank',reference='NPRINT-BANK')
bank_doc=document(post(path+'/pay',bank,get(path)))
bank_id=int(db(f'SELECT MAX(payment_id) FROM T_purchase_supplier_payments WHERE invoice_id={iid}')[0][0])
check(has(cash_doc,'16,520 YER') and has(cash_doc,'1,480 YER'), 'voucher keeps historical allocation and realized exchange loss')
check(has(bank_doc,'60 SAR') and has(bank_doc,'NPRINT-BANK') and (has(bank_doc,'25,200 YER') or has(bank_doc,'25200 YER')),'bank voucher preserves actual payment currency and YER equivalent')
reverse_doc=document(post(path+f'/reverse/{bank_id}',{'request_key':uuid.uuid4().hex,'payment_date':f['day'],'reason':'Synthetic reversal of bank payment'},get(path)))
voucher_reverse_id=int(db(f'SELECT MAX(payment_id) FROM T_purchase_supplier_payments WHERE invoice_id={iid}')[0][0])
check(reverse_doc['title']=='قيد عكسي' and has(reverse_doc,'-420 YER') and has(reverse_doc,'-60 SAR') and has(reverse_doc,'Synthetic reversal of bank payment'),'reversal voucher prints signed amount and actual reason')
check(read(path+f'/voucher/{bank_id}')['scopeLabel'].startswith('عُكست هذه الدفعة'),'original voucher marked reversed without changing original values')
check(has(read(receiving('POS32-ACCEPT-100-SAR')),'100 SAR'),'supplier payments do not rewrite the original purchase invoice')
# Legacy stock movement without supplier invoice is not presented as a payment.
post('receivings/cancelReceiving',{},get('receivings'))
post('receivings/setPrintAfterSale',{'recv_print_after_sale':'true'},get('receivings'))
legacy_page=post('receivings/add',{'item':'2000000000015'},get('receivings'))
legacy_key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',legacy_page)[1]
legacy_html=post('receivings/complete',{'receiving_request_key':legacy_key,'payment_type':'Cash'},legacy_page)
legacy_id=int(db('SELECT MAX(receiving_id) FROM T_receivings')[0][0])
check(document(legacy_html)['title']=='إيصال إستلام' and 'data-auto="1"' in legacy_html,'legacy receiving receipt uses PDF and automatic download when enabled')
check('data-auto="0"' in get(f'receivings/receipt/{legacy_id}'),'historical reprint does not automatically download')
post('receivings/setPrintAfterSale',{'recv_print_after_sale':'false'},get('receivings'))
snapshot=lambda: db('CHECKSUM TABLE T_receivings,T_receivings_items,T_inventory,T_item_quantities,T_purchase_currency_invoices,T_purchase_currency_invoice_lines,T_purchase_supplier_terms,T_purchase_supplier_payments,T_pos_cash_movements,T_quick_receipts,T_quick_receipt_invoice_lines,T_quick_invoice_line_reversals')
before=snapshot()
routes={'purchase-sar':receiving('POS32-ACCEPT-100-SAR'),'purchase-usd':receiving('POS32-USD'),'purchase-void':route('POS32-YER'),
    'receiving-reversal':f'receivings/receipt/{reverse_id}','quick-complete':route('NPRINT-Q-SAR')+f'?quick={first}','quick-receipt':f'quick_receipts/view/{first}',
    'legacy':f'receivings/receipt/{legacy_id}','quick-void':route('POS32-Q-SAR'),'supplier-cash':path+f'/voucher/{cash_id}','supplier-bank':path+f'/voucher/{bank_id}','supplier-reversal':path+f'/voucher/{voucher_reverse_id}'}
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True);page.set_default_timeout(20000)
    errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((h['base']+'/','blob:','data:')) else r.abort())
    page.add_init_script("window.print=()=>{throw new Error('browser page print called')}")
    page.goto(h['base']+'/login');page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    def download(key):
        link=page.locator('[data-receipt-download]');expect(link).to_have_attribute('href',re.compile(r'^blob:'))
        with page.expect_download() as event:link.click()
        file=out/(key+'.pdf');event.value.save_as(str(file))
        assert file.read_bytes().startswith(b'%PDF-')
        raw=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
        assert not re.search(r'https?://|Herd|127\.0\.0\.1',text,re.I)
        return text,run(['pdfinfo',str(file)],check=True,capture_output=True).stdout.decode()
    for key,endpoint in routes.items():
        response=page.goto(h['base']+'/'+endpoint);assert response.ok,(endpoint,response.status)
        text,info=download(key);check('A4' in info,key+' actual native A4 PDF, no page URL')
        if key=='purchase-sar':check('100 SAR' in text and '413 YER' in text and '41300 YER' in text.replace(',',''),'SAR original locked snapshot in printed PDF')
        if key=='purchase-usd':check('33.2 USD' in text and '43160 YER' in text.replace(',',''),'USD PDF exact invoice and historical YER amount')
        if key=='supplier-reversal':check('-60 SAR' in text and '-25200 YER' in text.replace(',',''),'reversal PDF signed original and actual currency')
        if key=='quick-complete':
            check('40' in text and '60' in text and '100 SAR' in text,'quick-complete PDF includes both allocations')
            check(page.locator(f'a[href$="quick_receipts/view/{first}"]').count()>=1,'full invoice provides contextual return link')
        if key=='supplier-cash':
            for size,points in [('thermal-58','164.409'),('thermal-80','226.772')]:
                page.select_option('[data-receipt-paper]',size)
                roll,info=download(key+'-'+size);check(points in info and '18000 YER' in roll.replace(',',''),'supplier voucher '+size+' preserves paid amount')
    page.route(h['base']+'/auto-receiving-fixture',lambda r:r.fulfill(body=legacy_html,content_type='text/html'))
    with page.expect_download() as event: page.goto(h['base']+'/auto-receiving-fixture')
    event.value.save_as(str(out/'legacy-auto.pdf'))
    check((out/'legacy-auto.pdf').read_bytes().startswith(b'%PDF-'),'automatic receiving PDF from committed HTML')
    for width in (320,390,1280):
        page.set_viewport_size({'width':width,'height':820});page.goto(h['base']+'/'+routes['quick-complete'])
        expect(page.locator('#show_print_button')).to_have_attribute('href',re.compile(r'^blob:'))
        assert page.locator('#show_print_button').bounding_box()['height']>=44
        assert page.locator('[data-pos-native-receipt]').bounding_box()['width']<=width+1
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
        expect(page.locator('table.pos-card-grid')).to_have_count(1)
        check(True,f'{width}px touch-ready purchasing PDF and full invoice cards')
    assert not errors,errors
    browser.close()
check(snapshot()==before,'print, download, paper changes and historical reads never modify purchasing, stock or payable records')
# Keep one other receiving location available, so Secure_Controller permits
# entering the module but the full-document line location guard must deny data.
db("INSERT INTO T_stock_locations(location_name,deleted) VALUES ('NPRINT-OTHER',0)")
other=int(db("SELECT location_id FROM T_stock_locations WHERE location_name='NPRINT-OTHER'")[0][0])
db(f"INSERT INTO T_permissions(permission_id,module_id,location_id) VALUES ('receivings_nprint_other','receivings',{other})")
db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('receivings_nprint_other',1,'office')")
# Remove only synthetic fixture's receiving-location grant and verify full-document boundary.
grants=db(f"""SELECT g.permission_id,g.menu_group FROM T_grants g JOIN T_permissions p ON p.permission_id=g.permission_id
    WHERE g.person_id=1 AND p.location_id={f['location']} AND p.permission_id LIKE 'receivings%'""")
assert grants
for permission,group in grants: db(f"DELETE FROM T_grants WHERE person_id=1 AND permission_id='{permission}'")
try:
    try: get(route('NPRINT-Q-SAR'));raise AssertionError('full invoice exposed outside authorized location')
    except HTTPError as error: check(error.code==403,'full purchase invoice rejects unauthorized stock locations')
finally:
    for permission,group in grants: db(f"INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('{permission}',1,'{group}')")
    db("DELETE FROM T_grants WHERE permission_id='receivings_nprint_other' AND person_id=1")
    db("DELETE FROM T_permissions WHERE permission_id='receivings_nprint_other'")
    db(f"DELETE FROM T_stock_locations WHERE location_id={other}")
print('Native purchase PDF acceptance completed.',flush=True)
