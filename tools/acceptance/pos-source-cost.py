#!/usr/bin/env python3
"""Original-currency sales display acceptance in a synthetic loopback-only POS."""
import json
import os
import re
from datetime import date
from decimal import Decimal as D
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, request, post, check, json_ok, fdata = (h[k] for k in ('db', 'request', 'post', 'check', 'json_ok', 'fdata'))
base, schema = h['base'], h['schema']
check(schema.startswith('pos_source_cost_') and h['urlsplit'](base).hostname == '127.0.0.1' and db('SELECT DATABASE()') == [[schema]], 'isolated local fixture')
check(db('SELECT COUNT(*) FROM T_items') == [['0']], 'fresh item database')
post('login', {'username':'admin','password':'pointofsale'}, request('login'))
page = request('config')
locale = fdata(page, 'locale_config_form')
locale.update(language='ar-EG:arabic', number_locale='en_US', currency_code='YER', currency_symbol='ر.ي', currency_decimals='0', quantity_decimals='0', tax_decimals='2', cash_decimals='0', timezone='Asia/Aden')
locale.pop('date_or_time_format', None)
json_ok(post('config/saveLocale',locale,page),'Arabic and YER display')
def set_cost(enabled, cart=None):
    page = request('config')
    fields = fdata(page,'general_config_form')
    fields.update(suggestions_first_column='name', suggestions_second_column='cost_price' if enabled else '', suggestions_third_column='')
    if cart is None:
        fields.pop('sales_show_purchase_cost', None) # old client: preserve the stored preference, including absence
    else:
        fields['sales_show_purchase_cost'] = '1' if cart else '0'
    json_ok(post('config/saveGeneral',fields,page),f'configured search cost {enabled}, cart {cart}')
set_cost(True)
loc = int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
def item(name, code, cost, qty, factor, base_unit, label, source=None):
    profile={'base_code':base_unit,'revision':0,'purchase_key':'u1','units':[{'key':'u1','label':label,'factor':factor,'sale_price':None,'barcode':code+'-PACK'}]}
    fields={'name':name, 'category':'Source Cost Fixture', 'item_number':code, 'description':'', 'unit_price':'100', 'cost_price':cost,
            'tax_names[]':[''], 'tax_percents[]':[''], 'receiving_quantity':'1', 'qty_per_pack':'1', 'reorder_level':'0',
            f'quantity_{loc}':qty,'unit_profile_json':json.dumps(profile,ensure_ascii=False)}
    if source:
        fields.update(fx_card_cost=source[0], fx_card_currency=source[1], fx_card_revision='0')
    return int(json_ok(post('items/save',fields,request('items')),'create '+code)['id'])
water=item('ماء تجريبي','SC-WATER','60','600','30','piece','كرتون',('2.5','SAR'))
rice=item('أرز تجريبي','SC-RICE','50','25','0.001','kg','جرام',('0.5','USD'))
yer=item('شاي تجريبي','SC-YER','60','300','10','piece','عبوة')
invoice_item=item('حليب تجريبي','SC-INVOICE','60','300','30','piece','كرتون')
def suggestions(term):
    return json.loads(request('sales/itemSearch?'+h['urlencode']({'term':term})))
check(any('75 SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'SAR carton uses recorded base cost times 30')
check(any('0.0005 USD' in row.get('label','') for row in suggestions('SC-RICE-PACK')), 'USD gram uses exact fractional factor')
check(any('600 YER' in row.get('label','') for row in suggestions('SC-YER-PACK')), 'unrecorded original falls back to accounting YER')
# Rate recorded later must not change original source amount.
page=request('purchase-fx')
rate=fdata(page,'purchase-fx-form');rate.update(currency='SAR',rate='450',source_reference='SC fixture rate')
post('purchase-fx/record',rate,page)
check(any('75 SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'live FX change does not change original source')
# Posted supplier invoice, exact original carton price and source anchor.
fields=dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country','comments','gender','agency_name','category','account_number','tax_id'),'')
fields.update(first_name='Source',last_name='Supplier',company_name='Source Supplier')
supplier=int(json_ok(post('suppliers/save',fields,request('suppliers')),'supplier fixture')['id'])
page=post('receivings/selectSupplier',{'supplier':supplier},request('receivings'))
page=post('receivings/add',{'item':'SC-INVOICE-PACK'},page)
key=re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"',page)[1]
line=re.search(r'data-pos-invoice-line="(\d+):',page)[1]
payload={'purchase_inline':'1','receiving_request_key':key,'purchase_currency':'SAR','purchase_invoice_date':str(date.today()),'purchase_invoice_reference':'SC-SAR-INVOICE',
         f'purchase_unit_price[{line}]':'75',f'purchase_discount[{line}]':'0',f'purchase_discount_type[{line}]':'fixed',f'purchase_charges[{line}]':'0'}
preview=json.loads(post('receivings/purchasePreview',payload,page))
check(D(preview['original_total'])==75 and D(preview['lines'][0]['base_quantity'])==30,'actual receipt preview exact')
post('receivings/complete',payload|{'purchase_preview_fingerprint':preview['fingerprint']},page)
check(any('75 SAR' in row.get('label','') for row in suggestions('SC-INVOICE-PACK')), 'posted original invoice source shown per carton')
check(db(f'SELECT currency_code,source_cost FROM T_fx_retail_sources WHERE item_id={invoice_item}') and db(f'SELECT currency_code FROM T_fx_retail_sources WHERE item_id={invoice_item}')==[['SAR']], 'invoice source anchored')
# Browser: authorized search results and compact cost line, no overflow.
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    pg=browser.new_page(viewport={'width':1280,'height':900});errors=[]
    pg.on('pageerror',lambda error:errors.append(str(error)))
    pg.route('**/*',lambda route:route.continue_() if route.request.url.startswith((base+'/','blob:','data:')) else route.abort())
    pg.set_default_timeout(15000)
    pg.goto(base+'/login');pg.fill('#input-username','admin');pg.fill('[name=password]','pointofsale');pg.click('#submit-button');pg.wait_for_url('**/home');pg.goto(base+'/sales')
    pg.fill('#item','SC-WATER-PACK')
    pick=pg.locator('.ui-autocomplete:visible').get_by_text('75 SAR',exact=False)
    expect(pick).to_be_visible();pick.click()
    cost=pg.locator('[data-pos-source-cost]').first
    expect(cost).to_contain_text('75 SAR')
    for width in (1280,768,390,360):
        pg.set_viewport_size({'width':width,'height':900})
        check(cost.evaluate('el=>el.scrollWidth<=el.clientWidth+2'),f'{width}px cost line fits')
    if os.getenv('POS_SOURCE_COST_DESKTOP_SCREENSHOT'):
        pg.set_viewport_size({'width':1280,'height':900});cost.scroll_into_view_if_needed();pg.screenshot(path=os.environ['POS_SOURCE_COST_DESKTOP_SCREENSHOT'])
    pg.set_viewport_size({'width':390,'height':900})
    if os.getenv('POS_SOURCE_COST_SCREENSHOT'):
        cost.scroll_into_view_if_needed();pg.screenshot(path=os.environ['POS_SOURCE_COST_SCREENSHOT'])
    check(not errors,'no JavaScript errors',errors)
    browser.close()
# Complete a real sale through a separate admin HTTP session; display source has no accounting effect.
post('cash_drawers/configure',{'name':'SC Drawer','sale_default':'1','withdraw_default':'1'},request('cash_drawers'))
drawer=int(db("SELECT id FROM T_pos_cash_drawers WHERE name='SC Drawer'")[0][0])
post('cash_drawers/open',{'drawer_id':drawer,'opening_cash':'10000'},request('cash_drawers'))
page=post('sales/changeMode',{'mode':'sale'},request('sales'))
page=post('sales/add',{'item':'SC-WATER-PACK'},page)
check('75 SAR' in page,'cart uses selected carton source cost')
form=fdata(page,'buttons_form');form.update(checkout_amount='3000',checkout_method='cash',checkout_intent='pay')
post('sales/complete',form,page)
rows=db(f'SELECT item_unit_price,item_cost_price,base_cost_price,base_quantity FROM T_sales_items WHERE item_id={water} ORDER BY sale_id DESC LIMIT 1')
check(rows and [D(v) for v in rows[0]]==[D(3000),D(1800),D(60),D(30)],'selling price and immutable YER accounting unchanged',rows)
# Configuration disabled and cashier without grant never receive original cost text.
set_cost(False)
check(not any('SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'disabled cost column sends no source cost')
page=post('sales/add',{'item':'SC-WATER-PACK'},request('sales'))
check('SC-WATER' in page and 'data-pos-source-cost' not in page and '75 SAR' not in page,'disabled cost column hides source on a populated cart')
set_cost(False, True)
check(not any('SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'independent cart enabled does not expose search cost')
page=request('sales')
check('SC-WATER' in page and 'data-pos-source-cost' in page and '75 SAR' in page,'independent cart enabled shows original selected unit cost')
set_cost(True, False)
check(any('75 SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'independent cart disabled preserves authorized search cost')
page=request('sales')
check('SC-WATER' in page and 'data-pos-source-cost' not in page and '75 SAR' not in page,'independent cart disabled hides populated cart cost')
set_cost(True, True)
fields=fdata(request('employees/view'),'employee_form')
fields.update(first_name='Test',last_name='Cashier',email='',username='sc_cashier',password='source-test-1234',repeat_password='source-test-1234',language='ar-EG:arabic',grant_home='home',grant_sales='sales',grant_sales_stock='sales_stock')
json_ok(post('employees/save',fields,request('employees/view')),'cashier fixture')
# New cookie jar for cashier prevents reusing privileged session.
h['cookie'].clear()
post('login',{'username':'sc_cashier','password':'source-test-1234'},request('login'))
check(not any('SAR' in row.get('label','') for row in suggestions('SC-WATER-PACK')), 'cashier API has no source cost')
page=post('sales/add',{'item':'SC-WATER-PACK'},request('sales'))
check('SC-WATER' in page and 'data-pos-source-cost' not in page and '75 SAR' not in page,'cashier populated cart hides source cost')
