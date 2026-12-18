#!/usr/bin/env python3
"""LAN/WAN-off simulation: two Chromium desktop/mobile profiles, loopback only."""
from playwright.sync_api import sync_playwright, expect
import os, re, subprocess
from decimal import Decimal
from urllib.parse import urlsplit

BASE=os.environ.get('POS_URL','http://127.0.0.1:8099').rstrip('/')
CLI=os.environ.get('POS_DB_CLI','/tmp/pos-runtime/db')
SCHEMA=os.environ.get('POS_ACCEPTANCE_DATABASE','')
assert urlsplit(BASE).scheme=='http' and urlsplit(BASE).hostname in {'127.0.0.1','localhost'}
assert re.fullmatch(r'(?:pos|ospos)\w*(?:test|p1|acceptance)\w*',SCHEMA)

def sql(q):
    return [line.split('\t') for line in subprocess.check_output([CLI,'-NBe',q],text=True).splitlines()]

assert sql('SELECT DATABASE()')==[[SCHEMA]]
assert sql('SELECT COUNT(*) FROM ospos_sales')==[['5']], 'Requires accepted phase-2 fixture, with no extra tickets'

def stock(code):
    return Decimal(sql(f"SELECT quantity FROM ospos_item_quantities JOIN ospos_items USING(item_id) WHERE item_number='{code}'")[0][0])

with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),args=[
        '--no-zygote','--disable-dev-shm-usage','--disable-breakpad','--disable-crash-reporter',
        '--disable-background-networking','--no-proxy-server','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1',
    ])
    for name, profile, code, item, price in [
        ('desktop',{'viewport':{'width':1366,'height':900}},'2000000000015','TEST-P1-A',200),
        ('mobile',p.devices['Pixel 7'],'2000000000022','TEST-P1-B',600),
    ]:
        context=browser.new_context(**profile,service_workers='block')
        denied=[]
        def local_only(route):
            if route.request.url.startswith(BASE+'/'):
                route.continue_()
            else:
                denied.append(urlsplit(route.request.url).hostname)
                route.abort()
        context.route('**/*',local_only)
        page=context.new_page()
        page.goto(BASE+'/login')
        page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
        page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
        with page.expect_response(lambda r:r.url==BASE+'/login' and r.request.method=='POST'):
            page.locator('button[type=submit],input[type=submit]').first.click()
        page.goto(BASE+'/sales')
        expect(page.locator('body')).to_contain_text('المبيعات')
        page.wait_for_function("typeof jQuery !== 'undefined' && jQuery('#item').data('ui-autocomplete') != null")
        prior=stock(code)
        field=page.locator('#item')
        field.fill('')
        field.press_sequentially(code)
        with page.expect_response(lambda r:r.url==BASE+'/sales/add' and r.request.method=='POST') as res:
            field.press('Enter')
        assert res.value.ok
        expect(page.locator('#cart_contents')).to_contain_text(item)
        expect(page.locator('#sale_total')).to_contain_text(str(price))
        page.locator('#amount_tendered:enabled').fill(str(price))
        with page.expect_response(lambda r:r.url==BASE+'/sales/addPayment' and r.request.method=='POST') as res:
            page.locator('#add_payment_button').click()
        assert res.value.ok
        with page.expect_response(lambda r:r.url==BASE+'/sales/complete' and r.request.method=='POST') as res:
            page.locator('#finish_sale_button').click()
        assert res.value.ok
        expect(page.locator('#sale_id')).to_contain_text('POS ')
        assert stock(code)==prior-1
        recorded=sql('SELECT (SELECT sale_id FROM ospos_sales ORDER BY sale_id DESC LIMIT 1),(SELECT SUM(payment_amount-cash_refund) FROM ospos_sales_payments WHERE sale_id=(SELECT MAX(sale_id) FROM ospos_sales))')
        assert Decimal(recorded[0][1])==price
        print(f'PASS POS-7 {name} simulated device, public network blocked, Arabic, barcode checkout; ticket {recorded[0][0]}, paid {price}, inventory -1, {len(denied)} external requests blocked',flush=True)
        context.close()
    assert sql('SELECT COUNT(*) FROM ospos_sales')==[['7']]
    browser.close()
