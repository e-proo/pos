#!/usr/bin/env python3
"""Approved register layout through the real, seeded, disposable loopback POS."""
import os
import json
import re
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, check = h['base'], h['schema'], h['db'], h['check']
assert h['urlsplit'](base).hostname == '127.0.0.1'
assert schema == 'ospos_demo' or schema.startswith('pos_')
assert db('SELECT DATABASE()') == [[schema]]
assert db("SELECT COUNT(*) FROM T_items WHERE item_number='2000000000015'") == [['1']]

def logout_safe(page):
    if page.locator('#cancel_sale_button').count():
        page.once('dialog', lambda d: d.accept())
        page.locator('#cancel_sale_button').click()
        expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(0)

def add(page, code, count):
    # The form can exist before the deferred register initializer has attached
    # barcode/Enter handlers after receipt navigation.
    page.wait_for_function("() => !!window.jQuery && !!jQuery('#item').data('ui-autocomplete')")
    inp = page.locator('#item')
    inp.fill(code)
    inp.press('Enter')
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(count)
    expect(page.locator('#item')).to_have_value('')
    expect(page.locator('[data-pos-register-status]')).to_be_hidden()

def screenshot(page, name):
    if os.environ.get('POS_SALES_WORKSPACE_OUTPUT'):
        page.screenshot(path=str(Path(os.environ['POS_SALES_WORKSPACE_OUTPUT']) / name), animations='disabled')

def login(page, user, password):
    page.goto(base+'/login')
    page.fill('#input-username',user)
    page.fill('[name=password]',password)
    page.click('#submit-button')
    page.wait_for_url('**/home')
    page.goto(base+'/sales')

def money(page):
    return Decimal(page.locator('#pos-checkout').get_attribute('data-total'))

def save(page):
    before = int(db('SELECT COALESCE(MAX(sale_id),0) FROM T_sales')[0][0])
    with page.expect_request(lambda r:r.method=='POST' and r.url.endswith('/sales/complete')) as submit:
        page.locator('.pos-sale-primary-finish').click()
    expect(page.locator('.pos-sales-receipt-card')).to_be_visible()
    expect(page.locator('#show_print_button')).to_have_attribute('href', re.compile(r'^blob:'), timeout=20000)
    expect(page.locator('[data-receipt-preview]')).to_have_attribute('data-pdf-ready','true',timeout=20000)
    rect=page.locator('#show_sales_button').bounding_box()
    check(rect['y']+rect['height'] <= page.viewport_size['height']+2,'receipt controls visible without scrolling')
    after = int(db('SELECT COALESCE(MAX(sale_id),0) FROM T_sales')[0][0])
    check(after > before and db(f'SELECT COUNT(*) FROM T_sales WHERE sale_id>{before}') == [['1']],'one actual committed sale')
    return after, submit.value.post_data

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
        args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    context = browser.new_context(viewport={'width':1267,'height':740},service_workers='block')
    context.route('**/*', lambda route:route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
    page = context.new_page()
    page.set_default_timeout(15000)
    errors = []
    page.on('pageerror',lambda e:errors.append(str(e)))
    login(page,os.environ['POS_TEST_USERNAME'],os.environ['POS_TEST_PASSWORD'])
    logout_safe(page)
    check(page.locator('.pos-app-header').is_visible() and page.locator('.pos-sale-cart-heading').is_visible(),'approved register shell')
    for i,barcode in enumerate(['2000000000015','2000000000022','2000000000039','2000000000046'],1):
        add(page,barcode,i)
    check(page.locator('#cart_contents .pos-sale-line:first-child .pos-sale-name').is_visible(),'product first and no separate update column')
    check(page.locator('[data-pos-update-line]').count()==0,'no redundant update button')
    check(page.locator('[data-pos-source-cost]').count()>=1,'authorized source cost visible')
    row=page.locator('.pos-sale-line').filter(has_text='حليب مستورد')
    page.locator('[data-pos-checkout-method="bank"]').click()
    page.fill('#checkout-amount','137')
    page.locator('#pos-sale-document-extra > summary').click()
    with page.expect_response(lambda r:r.request.method=='POST' and r.url.endswith('/sales/setComment')):
        page.fill('#comment','Layout test draft')
    before=money(page)
    row.locator('[data-pos-quantity="1"]').click()
    expect(row.locator('[name="quantity"][value="2"]')).to_have_count(1)
    expect(page.locator('[data-pos-register-status]')).to_be_hidden()
    check(money(page)>before,'stepper updates authoritative total')
    expect(page.locator('#checkout-amount')).to_have_value('137')
    expect(page.locator('#checkout-method')).to_have_value('bank')
    expect(page.locator('#comment')).to_have_value('Layout test draft')
    expect(page.locator('#pos-sale-document-extra')).to_have_attribute('open','')
    check(True,'tender and notes survive cart refresh')
    page.locator('[data-pos-checkout-method="cash"]').click()
    page.locator('#pos-checkout-exact').click()
    page.locator('#pos-sale-document-extra > summary').click()
    row.locator('[data-pos-discount-line]').click()
    expect(page.locator('#pos-sale-discount-dialog')).to_be_visible()
    page.fill('#pos-discount-value','10')
    page.select_option('#pos-discount-type','1')
    previous=money(page)
    page.click('#pos-discount-apply')
    expect(page.locator('#pos-sale-discount-dialog')).not_to_be_visible()
    expect(page.locator('[data-pos-register-status]')).to_be_hidden()
    check(money(page)==previous-20,'fixed discount applies per unit, once through real cart edit',(str(previous),str(money(page))))
    page.locator('#item').press('F2')
    check(page.locator('#item').evaluate('e=>document.activeElement===e'),'scan shortcut')
    for width,height in ((1267,740),(1440,900),(1280,768),(768,900),(390,844),(320,820)):
        page.set_viewport_size({'width':width,'height':height})
        page.evaluate('window.scrollTo(0,0)')
        page.wait_for_timeout(100)
        check(page.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),f'{width}px no horizontal overflow')
        if width>=992:
            rect=page.locator('.pos-sale-primary-finish').bounding_box()
            check(rect['y']+rect['height']<=height+2,f'{width}x{height} checkout button visible without scrolling',rect)
        if width==1267:screenshot(page,'sales-desktop.png')
        if width==390:screenshot(page,'sales-mobile.png')
    page.set_viewport_size({'width':390,'height':844})
    page.evaluate('window.scrollTo(0,0)')
    page.locator('#pos-sale-payment-shortcut').click()
    expect(page.locator('#checkout-amount')).to_be_focused()
    page.wait_for_timeout(180)
    screenshot(page,'sales-mobile-payment.png')
    due=Decimal(page.locator('#pos-checkout').get_attribute('data-cash-total'))
    page.fill('#checkout-amount',str(due+50))
    expect(page.locator('#checkout-feedback')).to_contain_text('50')
    page.set_viewport_size({'width':1267,'height':820})
    sale_id,payload=save(page)
    check('checkout_intent=pay' in payload,'cash checkout preserves intent')
    screenshot(page,'sales-actual-receipt.png')
    # Repeat the exact committed request; never create another sale.
    replay=page.request.post(base+'/sales/complete',data=payload,headers={'Content-Type':'application/x-www-form-urlencoded'})
    check(replay.ok and db(f'SELECT COUNT(*) FROM T_sales WHERE sale_id>{sale_id}')==[['0']],'repeated receipt request does not create a second sale')
    page.click('#show_sales_button')
    add(page,'2000000000015',1)
    page.locator('[data-pos-checkout-method="bank"]').click()
    expect(page.locator('#checkout-method')).to_have_value('bank')
    check(page.locator('[data-pos-checkout-method="bank"]').get_attribute('aria-pressed')=='true','conditional payment chips reflect actual select')
    page.fill('#checkout-amount','1')
    expect(page.locator('.pos-sale-primary-finish')).to_be_disabled()
    page.locator('#pos-checkout-exact').click()
    expect(page.locator('#checkout-amount')).to_have_value('')
    bank_id,payload=save(page)
    check('checkout_method=bank' in payload,'bank payment uses configured method')
    page.click('#show_sales_button')
    add(page,'2000000000015',1)
    expect(page.locator('#checkout-full-credit')).to_be_visible()
    expect(page.locator('#checkout-other-payments')).not_to_have_attribute('open','')
    expect(page.locator('[data-pos-checkout-method="bank"]')).to_contain_text('محافظ وبنوك')
    expect(page.locator('[data-pos-checkout-method="check"]')).to_have_count(0)
    page.click('#checkout-full-credit')
    expect(page.locator('#checkout-full-credit')).to_have_attribute('aria-pressed','true')
    expect(page.locator('.pos-sale-primary-finish')).to_be_disabled()
    page.click('[data-pos-checkout-method="cash"]')
    expect(page.locator('#checkout-amount')).to_have_value('')
    expect(page.locator('#checkout-full-credit')).to_have_attribute('aria-pressed','false')
    page.click('#checkout-full-credit')
    page.fill('#customer','أحمد')
    choice=page.locator('.ui-autocomplete:visible .ui-menu-item').filter(has_text='أحمد').first
    expect(choice).to_be_visible();choice.click()
    expect(page.locator('#checkout-amount')).to_have_value('0')
    page.check('#checkout-credit-confirm')
    credit_id,payload=save(page)
    check('checkout_intent=credit' in payload,'full credit retains customer confirmation')
    page.click('#show_sales_button')
    add(page,'2000000000015',1)
    page.locator('[data-pos-checkout-more]').click()
    expect(page.locator('#checkout-other-payments')).to_have_attribute('open','')
    label=page.locator('#checkout-method option[value=bank]').inner_text()
    page.locator('#payment_types').select_option(label=label,force=True)
    page.locator('#amount_tendered:enabled').fill('50')
    page.locator('#add_payment_button').click()
    expect(page.locator('#pos-checkout')).to_have_attribute('data-paid',re.compile(r'^50(?:[.]0+)?$'))
    split_id,payload=save(page)
    check(split_id>credit_id,'split tender previously entered is preserved and sale commits')
    page.click('#show_sales_button')
    add(page,'2000000000015',1)
    marker='LAYOUT-'+uuid4().hex
    page.locator('#pos-sale-document-extra > summary').click()
    with page.expect_response(lambda r:r.request.method=='POST' and r.url.endswith('/sales/setComment')):
        page.fill('#comment',marker)
    page.locator('#suspend_sale_button').click()
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(0)
    page.click('#show_suspended_sales_button')
    suspended=page.locator('#suspended_sales_table tbody tr').filter(has_text=marker)
    expect(suspended).to_have_count(1)
    suspended.locator('input[type=submit]').click()
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(1)
    check(True,'suspended sale resumes through retained dialog')
    logout_safe(page)
    page.select_option('#mode_form select[name="mode"]','return')
    expect(page.locator('.pos-sale-workspace')).to_have_attribute('data-pos-mode','return')
    page.fill('#item',f'POS {sale_id}')
    page.locator('#item').press('Enter')
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(4)
    check(page.locator('#finish_sale_button').is_visible() and not page.locator('[data-pos-quantity]').count(),'linked return review preserves constrained quantities')
    logout_safe(page)
    check(not errors,'no page errors in sale, payment, receipt or return',errors)
    # Cost is never added to the DOM by the layout when a restricted user signs in.
    h['post']('login',{'username':os.environ['POS_TEST_USERNAME'],'password':os.environ['POS_TEST_PASSWORD']},h['request']('login'))
    fields=h['fdata'](h['request']('employees/view'),'employee_form')
    user='layout_'+uuid4().hex[:8]
    fields.update(first_name='Test',last_name='Cashier',email='',username=user,password='layout-test-1234',repeat_password='layout-test-1234',language='ar-EG:arabic',grant_home='home',grant_sales='sales',grant_sales_stock='sales_stock')
    h['json_ok'](h['post']('employees/save',fields,h['request']('employees/view')),'restricted cashier fixture')
    restricted=browser.new_context(viewport={'width':390,'height':844},service_workers='block')
    restricted.route('**/*',lambda route:route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
    cashier=restricted.new_page()
    login(cashier,user,'layout-test-1234')
    add(cashier,'2000000000015',1)
    check(cashier.locator('[data-pos-source-cost]').count()==0,'restricted cashier receives no cost data')
    check(cashier.locator('#sales_takings_button').count()==0,'restricted cashier receives no daily report action')
    logout_safe(cashier)
    # A packaged product uses its configured unit factor and one stock balance.
    loc=int(db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0])
    code='LAYOUT-'+uuid4().hex[:10]
    profile={'base_code':'piece','revision':0,'purchase_key':'u1','units':[{'key':'u1','label':'كرتون','factor':'30','sale_price':None,'barcode':code+'-PACK'}]}
    fields={'name':'ماء معبأ تجريبي','category':'Layout fixture','item_number':code,'description':'','unit_price':'100','cost_price':'60','tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'1','qty_per_pack':'1','reorder_level':'0',f'quantity_{loc}':'600','unit_profile_json':json.dumps(profile,ensure_ascii=False)}
    h['json_ok'](h['post']('items/save',fields,h['request']('items')),'packaged item fixture')
    page.goto(base+'/sales')
    page.select_option('#mode_form select[name=mode]','sale')
    expect(page.locator('.pos-sale-workspace')).to_have_attribute('data-pos-mode','sale')
    add(page,code+'-PACK',1)
    expect(page.locator('.pos-sale-unit')).to_contain_text('30')
    expect(page.locator('.pos-sale-product-meta')).to_contain_text('600')
    expect(page.locator('.pos-sale-product-meta')).to_contain_text('20')
    before=money(page)
    page.locator('[data-pos-quantity="1"]').click()
    expect(page.locator('#cart_contents [name=quantity][value="2"]')).to_have_count(1)
    expect(page.locator('[data-pos-register-status]')).to_be_hidden()
    check(money(page)==before*2,'configured carton quantity and base stock remain coherent')
    logout_safe(page)
    browser.close()
