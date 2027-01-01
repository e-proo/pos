#!/usr/bin/env python3
"""Unified unit acceptance: disposable local DB, actual HTTP and Chromium layouts."""
import json, os, re
from decimal import Decimal as D
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, request, post, check, json_ok, fdata = (h[k] for k in ('db','request','post','check','json_ok','fdata'))
base=h['base']; schema=h['schema']
check(schema.startswith('pos_units_') and h['urlsplit'](base).hostname == '127.0.0.1' and db('SELECT DATABASE()')==[[schema]], 'isolated test only')
check(db('SELECT COUNT(*) FROM T_items') == [['0']], 'clean items')
post('login',{'username':'admin','password':'pointofsale'}, request('login'))
page=request('config')
l=fdata(page,'locale_config_form')
l.update(language='ar-EG:arabic',number_locale='en_US',currency_code='YER',currency_symbol='ر.ي',currency_decimals='0',quantity_decimals='0',tax_decimals='2',cash_decimals='0',timezone='Asia/Aden')
l.pop('date_or_time_format',None)
json_ok(post('config/saveLocale',l,page),'Arabic / YER; global quantity precision zero')
loc=int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
unit={'base_code':'piece','revision':0,'purchase_key':'u1','units':[
 {'key':'u1','label':'كرتون','factor':'30','sale_price':'2700','barcode':'WATER-CASE-30'},
 {'key':'u2','label':'ربطة','factor':'6','sale_price':'550','barcode':'WATER-PACK-6'}]}
def item(name,barcode,price,cost,qty,profile):
    fields={'name':name,'category':'UnitFixture','item_number':barcode,'description':'','unit_price':price,'cost_price':cost,
     'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'1','qty_per_pack':'1','reorder_level':'0',
     f'quantity_{loc}':qty,'unit_profile_json':json.dumps(profile,ensure_ascii=False)}
    return int(json_ok(post('items/save',fields,request('items')),'create item '+barcode)['id'])
water=item('ماء تجريبي','WATER-ONE','100','60','600',unit)
rice=item('أرز تجريبي','RICE-KG','400','300','50',{'base_code':'kg','revision':0,'purchase_key':'u1','units':[
 {'key':'u1','label':'كيس','factor':'25','sale_price':'9500','barcode':'RICE-BAG'},
 {'key':'u2','label':'جرام','factor':'0.001','sale_price':None,'barcode':None}]})
auto=item('منتج باركود تجريبي','000123450001','100','60','100',{'base_code':'piece','revision':0,'purchase_key':'u1','units':[
 {'key':'u1','label':'كرتون 10','factor':'10','sale_price':None,'barcode':'000123450002'},
 {'key':'u2','label':'ربطة 5','factor':'5','sale_price':None,'barcode':'000123450003'}]})
stock=lambda i: D(db(f'SELECT quantity FROM T_item_quantities WHERE item_id={i} AND location_id={loc}')[0][0])
check(stock(water)==600 and stock(rice)==50,'one physical balance per item')
# review through the actual browser: rendered dialogs, live decimal count, submit real count
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    pg=browser.new_page(viewport={'width':1280,'height':900})
    pg.set_default_timeout(15000)
    errors=[];pg.on('pageerror',lambda e:errors.append(str(e)))
    pg.route('**/*',lambda r:r.continue_() if r.request.url.startswith((base+'/','blob:','data:')) else r.abort())
    pg.goto(base+'/login');pg.fill('#input-username','admin');pg.fill('[name=password]','pointofsale');pg.click('#submit-button');pg.wait_for_url('**/home')
    pg.goto(base+'/items')
    auto_edit=pg.locator(f'a[href*="items/view/{auto}"]').first
    expect(auto_edit).to_be_attached()
    auto_edit.click(force=True)
    barcode_form=pg.locator('.modal:visible #item_form')
    expect(barcode_form).to_be_visible()
    main_code=barcode_form.locator('#item_number')
    main_code.fill('000123450011')
    main_code.press('Enter')
    pg.wait_for_timeout(700)
    expect(barcode_form).to_be_visible()
    check(db(f'SELECT item_number FROM T_items WHERE item_id={auto}')==[['000123450001']], 'main-barcode scanner Enter never saves the draft')
    row=barcode_form.locator('[data-unit-row]').first
    row.locator('details summary').click()
    carton_code=row.locator('[data-unit-barcode]')
    carton_code.fill('000123450012')
    carton_code.press('Enter')
    pg.wait_for_timeout(700)
    expect(barcode_form).to_be_visible()
    check(db(f"SELECT barcode FROM T_pos_item_unit_options WHERE item_id={auto} AND unit_key='u1'")==[['000123450002']], 'unit-barcode scanner Enter never saves the draft')
    pg.locator('.modal:visible #submit').click()
    expect(barcode_form).to_be_hidden(timeout=15000)
    check(db(f'SELECT item_number FROM T_items WHERE item_id={auto}')==[['000123450011']], 'explicit Save persists main barcode with leading zeroes')
    check(db(f"SELECT barcode, sale_price IS NULL FROM T_pos_item_unit_options WHERE item_id={auto} AND unit_key='u1'")==[['000123450012','1']], 'explicit Save persists carton barcode and blank selling price')
    edit=pg.locator(f'a[href*="items/view/{water}"]').first
    expect(edit).to_be_attached()
    edit.click(force=True)
    panel=pg.locator('.modal:visible [data-pos-unit-profile]')
    expect(panel).to_be_visible()
    expect(panel.locator('[data-unit-row]')).to_have_count(2)
    expect(panel.locator('[data-unit-purchase]')).to_have_value('u1')
    for width in (1280,768,390,360):
        pg.set_viewport_size({'width':width,'height':900})
        panel.scroll_into_view_if_needed()
        check(panel.evaluate('el => el.scrollWidth <= el.clientWidth+2'),f'{width}px unit configuration fits')
    pg.set_viewport_size({'width':390,'height':900})
    pg.screenshot(path='/tmp/pos-units-mobile-profile.png')
    pg.locator('.modal:visible .bootstrap-dialog-close-button button').click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    # click count action from same real stock catalogue
    pg.set_viewport_size({'width':1280,'height':900})
    count=pg.locator(f'a[href*="items/inventory/{water}"]').first
    expect(count).to_be_attached()
    count.scroll_into_view_if_needed();count.click()
    counter=pg.locator('.modal:visible [data-pos-unit-count]')
    expect(counter).to_be_visible()
    expect(counter.locator('[data-count-current]')).to_contain_text('20')
    counter.locator('[data-count-packs]').fill('19')
    counter.locator('[data-count-loose]').fill('25')
    expect(counter.locator('[data-count-total]')).to_contain_text('595')
    expect(counter.locator('[data-count-delta]')).to_contain_text('−5')
    counter.locator('[name=trans_comment]').fill('جرد تجريبي')
    for width in (1280,768,390,360):
        pg.set_viewport_size({'width':width,'height':900})
        check(counter.evaluate('el => el.scrollWidth <= el.clientWidth+2'),f'{width}px count fits viewport')
        check(counter.locator('[data-count-packs]').bounding_box()['height']>=44,f'{width}px touch-sized count input')
    pg.set_viewport_size({'width':390,'height':900})
    pg.screenshot(path='/tmp/pos-units-mobile-count.png')
    pg.locator('.modal:visible #submit').click()
    expect(counter).to_be_hidden()
    check(stock(water)==595,'mixed-unit count saved 595 base, exact variance')
    check(not errors,'no JavaScript exceptions',errors)
    browser.close()
# sale and purchase paths use actual HTTP, exact immutable line data
post('cash_drawers/configure',{'name':'Unit test drawer','sale_default':'1','withdraw_default':'1'},request('cash_drawers'))
drawer=int(db("SELECT id FROM T_pos_cash_drawers WHERE name='Unit test drawer'")[0][0])
post('cash_drawers/open',{'drawer_id':drawer,'opening_cash':'10000'},request('cash_drawers'))
page=post('sales/changeMode',{'mode':'sale'},request('sales'))
# Exact barcode lookup is a different path from pressing Enter on the scan field.
base_matches=json.loads(request('sales/itemSearch?term=000123450011'))
carton_matches=json.loads(request('sales/itemSearch?term=000123450012'))
check(base_matches[0]['value']==f'UNIT:{auto}:base', 'exact product barcode returns the base measure')
check([entry['value'] for entry in carton_matches]==[f'UNIT:{auto}:u1'], 'exact carton barcode returns only the selected carton')
page=post('sales/add',{'item':' 000123450012 '},page)
page=post('sales/add',{'item':'000123450011'},page)
form=fdata(page,'buttons_form');form.update(checkout_amount='1100',checkout_method='cash',checkout_intent='pay')
post('sales/complete',form,page)
auto_sale=int(db('SELECT MAX(sale_id) FROM T_sales')[0][0])
check(db(f'SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items WHERE sale_id={auto_sale} ORDER BY line')==[['u1','1.000','10.000','1000.00'],['base','1.000','1.000','100.00']], 'raw main and carton barcodes, automatic carton price = 10 x 100')
check(stock(auto)==89, 'one carton and one piece deduct exactly eleven pieces')
page=request('sales')
page=post('sales/add',{'item':'WATER-CASE-30'},page)
page=post('sales/add',{'item':'WATER-PACK-6'},page)
page=post('sales/add',{'item':'WATER-ONE'},page)
check('كرتون' in page and 'ربطة' in page,'selected-measure scans in same register')
# submit exact payment, no customer required
form=fdata(page,'buttons_form');form.update(checkout_amount='3350',checkout_method='cash',checkout_intent='pay')
receipt=post('sales/complete',form,page)
check(db('SELECT COUNT(*) FROM T_sales WHERE sale_status=0')!=[['0']] or db('SELECT COUNT(*) FROM T_sales_items')==[['3']], 'mixed sale committed')
sale=int(db('SELECT MAX(sale_id) FROM T_sales')[0][0])
rows=db(f'SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items WHERE sale_id={sale} ORDER BY line')
check(rows==[['u1','1.000','30.000','2700.00'],['u2','1.000','6.000','550.00'],['base','1.000','1.000','100.00']],'exact historical selected quantities, prices and base effects',rows)
check(stock(water)==558,'mixed sale deducted 37 base pieces only')
# measured base sale, independent of global quantity display precision
page=post('sales/add',{'item':'RICE-KG'},request('sales'))
line=re.search(r'id="cart_(\d+)"',page)[1]
form=fdata(page,f'cart_{line}');form.update(quantity='0.25',price='400',discount='0',discount_type='0')
page=post('sales/editItem/'+line,form,page)
form=fdata(page,'buttons_form');form.update(checkout_amount='100',checkout_method='cash',checkout_intent='pay')
post('sales/complete',form,page)
check(stock(rice)==D('49.750'),'fractional kg stock deducted exactly')
# receive two cartons, including a price which does not divide exactly by 30
page=post('receivings/changeMode',{'mode':'receive'},request('receivings'))
page=post('receivings/add',{'item':'WATER-CASE-30'},page)
line=re.search(r'id="cart_(\d+)"',page)[1]
form=fdata(page,f'cart_{line}');form.update(quantity='2',price='1000',discount='0',discount_type='0',receiving_quantity='30')
page=post('receivings/editItem/'+line,form,page)
key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]
post('receivings/complete',{'receiving_request_key':key,'payment_type':'Cash'},page)
check(stock(water)==618,'receipt of 2 cartons adds 60 pieces')
rows=db('SELECT unit_key,quantity_purchased,receiving_quantity,unit_purchase_price,unit_line_total FROM T_receivings_items ORDER BY receiving_id DESC LIMIT 1')
check(rows==[['u1','2.000','30.000','1000.00000000','2000.0000']],'receipt records exact selected price and total',rows)

# Historical unit is retained for a linked return even if current pack is edited.
page=post('sales/changeMode',{'mode':'return'},request('sales'))
page=post('sales/add',{'item':f'POS {sale}'},page)
check('كرتون' in page and 'ربطة' in page,'linked return displays original measures')
lines=re.findall(r'id="cart_(\d+)"',page)
check(len(lines)==3,'three original lines available for return')
for line in lines:
    if line!='1': page=post('sales/deleteItem/'+line,{},page)
form=fdata(page,'buttons_form')
form.update(return_channel='cash',return_reference='',return_confirmed='1')
post('sales/complete',form,page)
check(stock(water)==648,'return of original carton restores exactly 30 pieces')
rows=db('SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items ORDER BY sale_id DESC LIMIT 1')
check(rows==[['u1','-1.000','-30.000','2700.00']],'return uses original unit and price',rows)

# Foreign supplier amount per carton, not per piece.
from datetime import date
fields=dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country','comments','gender','agency_name','category','account_number','tax_id'),'')
fields.update(first_name='Unit',last_name='Supplier',company_name='Unit Supplier')
supplier=int(json_ok(post('suppliers/save',fields,request('suppliers')),'supplier fixture')['id'])
page=request('purchase-fx')
fxform=fdata(page,'purchase-fx-form');fxform.update(currency='SAR',rate='450',source_reference='UNIT-FX-TEST')
post('purchase-fx/record',fxform,page)
page=post('receivings/selectSupplier',{'supplier':supplier},request('receivings'))
page=post('receivings/add',{'item':'WATER-CASE-30'},page)
key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]
line=re.search(r'data-pos-invoice-line="(\d+):',page)[1]
payload={'purchase_inline':'1','receiving_request_key':key,'purchase_currency':'SAR','purchase_invoice_date':str(date.today()),'purchase_invoice_reference':'UNIT-SAR-001',
  f'purchase_unit_price[{line}]':'2.5',f'purchase_discount[{line}]':'0',f'purchase_discount_type[{line}]':'fixed',f'purchase_charges[{line}]':'0'}
preview=json.loads(post('receivings/purchasePreview',payload,page))
check(D(preview['original_total'])==D('2.5') and D(preview['total'])==D('1125') and D(preview['lines'][0]['base_quantity'])==30,'foreign supplier invoice per carton exact')
post('receivings/complete',payload|{'purchase_preview_fingerprint':preview['fingerprint']},page)
check(stock(water)==678,'foreign carton receipt adds 30 pieces')
rows=db("SELECT original_measure_price,original_measure_quantity,original_measure_factor,base_quantity,original_line_total,historical_yer_total FROM T_purchase_currency_invoice_lines ORDER BY line_id DESC LIMIT 1")
check(rows==[['2.50000000','1.000','30.000','30.000','2.5000','1125.0000']],'supplier retains original unit price and exact financial history',rows)

# Stale selected unit cannot post after its definition changes; no stock reinterpretation.
page=post('sales/changeMode',{'mode':'sale'},request('sales'))
page=post('sales/add',{'item':'WATER-CASE-30'},page)
revised=json.loads(json.dumps(unit))
revised['revision']=1
revised['units'][0]['label']='كرتون 24'
revised['units'][0]['factor']='24'
fields={'name':'ماء تجريبي','category':'UnitFixture','item_number':'WATER-ONE','description':'',
'unit_price':'100','cost_price':'60','tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'30','qty_per_pack':'1','reorder_level':'0',
f'quantity_{loc}':'600','unit_profile_json':json.dumps(revised,ensure_ascii=False)}
json_ok(post(f'items/save/{water}',fields,request('items')),'unit revision changed after sale cart opened')
check(stock(water)==678,'unit editing did not overwrite current stock')
before=db('SELECT COUNT(*) FROM T_sales_items')
form=fdata(page,'buttons_form');form.update(checkout_amount='2700',checkout_method='cash',checkout_intent='pay')
post('sales/complete',form,page)
check(stock(water)==678 and db('SELECT COUNT(*) FROM T_sales_items')==before,'stale unit snapshot refused without stock or sale writes')

# Quick receipt uses the current default purchase measure and persists its label.
import datetime
from zoneinfo import ZoneInfo
quick={'supplier_id':str(supplier),'item_id':str(water),'location_id':str(loc),
'receiving_reference':'UNIT-QUICK-001','units_received':'2',
'effective_at':datetime.datetime.now(ZoneInfo('Asia/Aden')).strftime('%Y-%m-%dT%H:%M'),'provisional_unit_cost':''}
post('quick_receipts/draft',quick,request('quick_receipts'))
row=db("SELECT units_received,pack_factor,base_quantity,base_unit,unit_label FROM T_quick_receipts WHERE receiving_reference='UNIT-QUICK-001'")
check(row==[['2.000','24.000','48.000','حبة','كرتون 24']],'quick receipt default snapshot reflects explicit unit configuration',row)
check(stock(water)==678,'quick draft does not move stock')
