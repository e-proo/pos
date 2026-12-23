#!/usr/bin/env python3
"""Audited correction acceptance. Synthetic isolated loopback database only."""
import json,re,os
import unicodedata
from subprocess import run
from playwright.sync_api import sync_playwright, expect
from decimal import Decimal as D
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from uuid import uuid4
f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h,act,drawer,scalar,total,collect,forbidden = (f[k] for k in ('h','act','drawer','scalar','total','collect','forbidden'))
assert urlsplit(h.base).hostname in ('127.0.0.1','localhost') and 'test' in h.schema
today=f['today']
def create_customer(name):
    return int(h.json_ok(h.post('customers/save',dict(f['customer_fields'],first_name=name),h.request('customers')),name)['id'])
def opening(cid,reference,amount):
    page=h.post('opening-balances/preview',{'customer_id':cid,'source_ref':reference,'amount':amount,'due_date':'','effective_date':str(f['yesterday'])},h.request('opening-balances'))
    key=re.search(r'name="key" value="([^"]+)"',page)[1]
    h.post('opening-balances/approve',{'key':key,'confirmed':'yes'},page)
    return int(scalar(f"SELECT opening_id FROM T_customer_opening_balances WHERE source_ref='{reference}'"))
def get_balance(cid):
    return D(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'])
def new_receipt(cid,amount,channel='cash',reference=''):
    receipt,form=collect(f'collections/account/{cid}',amount,channel,reference)
    return int(scalar(f"SELECT receipt_id FROM T_customer_collection_receipts WHERE request_key='{form['request_key']}'"))
def preview(rid,target,amount,channel='cash',reference='',mode='correct'):
    path=f'collections/correction/{rid}'
    form=h.fdata(h.request(path),'collection-correction-form')
    form.update(target=str(target),amount=str(amount),channel=channel,reference=reference,reason='Verified test correction',mode=mode)
    try: body=h.post(path,form)
    except Exception as e:
        if hasattr(e,'read'): print('PREVIEW ERROR', h.clean(e.read().decode())[-900:],flush=True)
        raise
    confirmed=h.fdata(body,'correction-confirm-form')
    confirmed['acknowledged']='1'
    return path,form,confirmed,body
def correct(rid,target,amount,channel='cash',reference='',mode='correct'):
    path,form,confirmed,body=preview(rid,target,amount,channel,reference,mode)
    result=h.post(path,confirmed)
    return path,confirmed,result,h.db(f'SELECT reversal_receipt_id,replacement_receipt_id,scope FROM T_customer_collection_corrections WHERE original_receipt_id={rid}')[0]
def shift_id(): return int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
inventory=lambda:h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities,T_sales_items')
stock=inventory()
a=create_customer('CorrectionOne')
b=create_customer('CorrectionTwo')
opening(a,'CORRECTION-A',1000)
opening(b,'CORRECTION-B',1000)
act('open',{'drawer_id':drawer,'opening_cash':'10000'})
shift=shift_id()
rid=new_receipt(a,800)
h.check(get_balance(a)==200 and total(shift,'cash')==800,'fixture wrong receipt 800')
original=h.db(f'SELECT * FROM T_customer_collection_receipts WHERE receipt_id={rid}')
path,form,confirmed,body=preview(rid,a,300)
h.check(get_balance(a)==200 and total(shift,'cash')==800,'preview has no financial impact')
h.check(forbidden(lambda:h.post(path,dict(confirmed,acknowledged='0')),409),'explicit acknowledgement required')
h.check(forbidden(lambda:h.request(path,{k:v for k,v in confirmed.items() if 'csrf' not in k.lower()}),403),'missing CSRF denied')
h.check(get_balance(a)==200 and total(shift,'cash')==800,'invalid confirmations made no financial writes')
h.post(path,confirmed)
reverse,replacement,scope=h.db(f'SELECT reversal_receipt_id,replacement_receipt_id,scope FROM T_customer_collection_corrections WHERE original_receipt_id={rid}')[0]
h.check(scope=='open' and get_balance(a)==700 and total(shift,'cash')==300,'open shift expected cash corrected to 300')
h.check(h.db(f'SELECT * FROM T_customer_collection_receipts WHERE receipt_id={rid}')==original,'original receipt unchanged')
h.check(scalar("SELECT COUNT(*) FROM T_pos_cash_movements WHERE note='Verified test correction'")=='0','drawer history carries no private correction reason')
h.check(h.db(f'SELECT receipt_id,amount FROM T_customer_collection_receipts WHERE receipt_id IN ({reverse},{replacement}) ORDER BY receipt_id')==[[reverse,'-800.00'],[replacement,'300.00']],'signed reversal and replacement recorded separately')
snap=f['checksums']();h.post(path,confirmed)
h.check(snap==f['checksums']() and get_balance(a)==700,'replay no duplicate')
h.check(forbidden(lambda:h.request(path),409),'cannot correct a superseded original')
h.check(inventory()==stock,'correction did not change sales or inventory')
# A different customer and channel: proof old customer restored, bank linked once.
rid=new_receipt(a,200)
path,confirm,body,row=correct(rid,b,200,'bank','CORRECT-BANK')
h.check(get_balance(a)==700 and get_balance(b)==800 and total(shift,'cash')==300 and total(shift,'bank')==200,'wrong customer and tender corrected in one transaction')
# close with reconciled cash/bank, then record historical bookkeeping correction
version=int(scalar(f'SELECT version FROM T_pos_cash_shifts WHERE id={shift}'))
act('close',{'shift_id':shift,'version':version,'counted_cash':'10300','counted_bank':'200','counted_check':'0'})
closed=h.db(f'SELECT * FROM T_pos_cash_shifts WHERE id={shift}')
act('open',{'drawer_id':drawer,'opening_cash':'10000'})
new_shift=shift_id()
rid=int(row[1])
path,confirm,body,history=correct(rid,b,100,'bank','CORRECT-HISTORY')
h.check(history[2]=='historical' and get_balance(b)==900 and total(new_shift,'cash')==0 and total(new_shift,'bank')==0,'historical correction does not touch new shift')
h.check(h.db(f'SELECT * FROM T_pos_cash_shifts WHERE id={shift}')==closed,'closed shift unchanged')
h.check('CORRECT-HISTORY' in body,'replacement shows bank reference')
h.check(str(history[0]) in h.request(f'cash_drawers?shift={shift}'),'manager can see historical correction outside closure totals')
# actual full refund via the configured withdrawal drawer
withdraw_drawer=f['fixture']['drawer_b']
act('open',{'drawer_id':withdraw_drawer,'opening_cash':'10000'})
withdraw_shift=int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={withdraw_drawer}'))
rid=new_receipt(a,100)
path,confirm,body,refund=correct(rid,a,0,'cash','',mode='refund')
h.check(refund[2]=='refund' and get_balance(a)==700 and total(new_shift,'cash')==100 and total(withdraw_shift,'cash')==-100,'actual full cash refund uses authorized withdrawal drawer once')
# Bank payout records the actual outgoing reference and debit in the withdrawal shift.
rid=new_receipt(b,120,'bank','PAID-IN-120')
path=f'collections/correction/{rid}'
form=h.fdata(h.request(path),'collection-correction-form')
form.update(target=str(b),amount='0',channel='bank',reference='PAID-IN-120',reason='Actual bank refund',mode='refund')
h.check(forbidden(lambda:h.post(path,form),409),'bank payout rejects original incoming payment reference')
old_bank=total(new_shift,'bank');withdraw_bank=total(withdraw_shift,'bank')
path,confirm,body,bank_refund=correct(rid,b,0,'bank','PAID-OUT-120',mode='refund')
h.check(bank_refund[2]=='refund' and get_balance(b)==900 and total(new_shift,'bank')==old_bank and total(withdraw_shift,'bank')==withdraw_bank-120,
        'actual bank refund posts once in withdrawal shift with explicit outgoing reference')
h.check(inventory()==stock,'all corrections preserve sale and inventory history')
# Grouped bank receipt spans older imported opening and a real new sale.
c=create_customer('CorrectionGrouped')
opening(c,'CORRECTION-C',600)
f['checkout'].__globals__['cid']=c
sale,_=f['checkout'](1,'0',today)
stock=inventory()
rid=new_receipt(c,750,'bank','GROUP-BANK')
row=h.db(f'SELECT opening_id,sale_id,amount FROM T_customer_collection_receipts WHERE receipt_id={rid} OR parent_receipt_id={rid} ORDER BY receipt_id')
h.check(row[0][2]=='600.00' and row[1]==['NULL',str(sale),'150.00'],'collection spans exact opening and credit allocations')
initial_bank=total(new_shift,'bank');initial_cash=total(new_shift,'cash')
path,confirm,body,group=correct(rid,c,300,'cash')
rows=h.db(f'SELECT opening_id,sale_id,amount FROM T_customer_collection_receipts WHERE receipt_id={group[0]} OR parent_receipt_id={group[0]} ORDER BY receipt_id')
h.check([x[2] for x in rows]==['-600.00','-150.00'] and get_balance(c)==5300,'group reversal restores both sources, replacement FIFO')
h.check(total(new_shift,'bank')==initial_bank-750 and total(new_shift,'cash')==initial_cash+300 and inventory()==stock,'group correction has one reversal tender and one replacement tender; stock unchanged')
payments=h.db(f"SELECT SUM(p.payment_amount),COUNT(*) FROM T_sales_payments p JOIN T_customer_collection_receipts r ON r.payment_id=p.payment_id WHERE p.sale_id={sale}")[0]
h.check(D(payments[0])==0 and int(payments[1])==2,'native invoice payment compensation nets zero')
# Signed row visible in ledger and aggregate statement.
body=h.request(f'customers/statementPrint/{c}?range=all&format=csv')
h.check('5300.00' in body and 'سند عكس القبض' in body,'statement includes distinct correction and correct balance')
# Expired/stale review after another operation; denied without a half correction.
rid=new_receipt(c,100)
path,form,confirm,body=preview(rid,c,50)
new_receipt(c,1)
snap=f['checksums']()
h.check(forbidden(lambda:h.post(path,confirm),409) and snap==f['checksums'](),'stale preview cannot post')
# Cashier with sales-report permission still cannot correct.
switch=f['fixture']['switch']
cashier=f['fixture']['a']
h.db(f"INSERT IGNORE INTO T_grants(permission_id,person_id,menu_group) SELECT permission_id,{cashier},menu_group FROM T_grants WHERE person_id=1 AND permission_id IN ('customers','reports_sales')")
switch('cashier_a')
restricted_receipt=h.request(f'collections/receipt/{group[1]}')
h.check('Verified test correction' not in restricted_receipt,'non-admin receipt hides private audit reason')
h.check(forbidden(lambda:h.request(path),403) and forbidden(lambda:h.post(path,confirm),403),'non-admin with grants denied for GET and POST')
switch('admin')
# Actual browser interaction, autocomplete and review at phone/desktop widths.
rid=new_receipt(a,100)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True)
    page.set_default_timeout(15000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((h.base+'/','blob:','data:')) else r.abort())
    page.goto(h.base+'/login')
    page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    for width in (320,390,1280):
        page.set_viewport_size({'width':width,'height':810})
        response=page.goto(h.base+f'/collections/correction/{rid}');assert response.ok
        expect(page.locator('#collection-correction-form')).to_be_visible()
        h.check(page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'),f'correction form no horizontal overflow {width}')
        page.fill('#correction-customer','CorrectionTwo')
        page.locator('.ui-menu-item-wrapper').filter(has_text='CorrectionTwo').first.click()
        expect(page.locator('#correction-target')).to_have_value(str(b))
        page.fill('#correction-amount','50')
        page.fill('#correction-reason','Browser correction')
        page.locator('#collection-correction-form button[type=submit]').click()
        expect(page.locator('#correction-confirm-form')).to_be_visible()
        h.check(page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'),f'correction preview no horizontal overflow {width}')
        h.check(page.locator('#correction-confirm-form button[type=submit]').bounding_box()['height']>=44,f'confirm touch target {width}')
    page.locator('#correction-confirm-form input[name=acknowledged]').check()
    page.locator('#correction-confirm-form button[type=submit]').click()
    page.wait_for_url('**/collections/receipt/*')
    expect(page.locator('[data-receipt-download]')).to_have_attribute('href',re.compile('^blob:'))
    with page.expect_download() as event: page.locator('[data-receipt-download]').click()
    raw=run(['pdftotext','-layout',str(event.value.path()),'-'],check=True,capture_output=True).stdout.decode()
    text=unicodedata.normalize('NFKC',raw)
    h.check('سند القبض البديل' in re.sub(r'\s+',' ',text) and '50' in text and 'Browser correction' not in text,'actual Arabic correction replacement PDF excludes internal reason')
    browser.close()
h.check(get_balance(a)==700 and get_balance(b)==850,'browser correction applies one replacement to selected customer')
print('Collection correction acceptance successful',flush=True)
