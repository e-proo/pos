#!/usr/bin/env python3
"""Regression for POS-81 using the visible picker and real session on disposable loopback."""
import os
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, check = h['base'], h['schema'], h['db'], h['check']
assert h['urlsplit'](base).hostname == '127.0.0.1'
assert schema.startswith('pos_') and db('SELECT DATABASE()') == [[schema]]
assert db("SELECT COUNT(*) FROM T_items WHERE item_number='2000000000015'") == [['1']]
before = db('SELECT COUNT(*) FROM T_sales')
stock = db('SELECT item_id,location_id,quantity FROM T_item_quantities ORDER BY item_id,location_id')

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
        args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    ctx = browser.new_context(viewport={'width':1267,'height':740},service_workers='block')
    ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
    page = ctx.new_page()
    page.set_default_timeout(15000)
    page.goto(base+'/login')
    page.fill('#input-username',os.environ['POS_TEST_USERNAME'])
    page.fill('[name=password]',os.environ['POS_TEST_PASSWORD'])
    page.click('#submit-button')
    page.wait_for_url('**/home')
    page.goto(base+'/sales')
    mode = page.locator('#mode_form select[name=mode]')
    menu = page.locator('#mode_form .bootstrap-select').first

    def choice(value):
        options = mode.locator('option').evaluate_all('os=>os.map(o=>o.value)')
        assert value in options
        menu.locator('button.dropdown-toggle').click()
        # The first option was clipped to one CSS pixel by a nested li:first-child selector.
        option = menu.locator('ul.dropdown-menu.inner > li').nth(options.index(value))
        expect(option).to_be_visible()
        geom = option.evaluate('e=>({width:e.offsetWidth,height:e.offsetHeight,clip:getComputedStyle(e).clipPath})')
        check(geom['width']>24 and geom['height']>20 and geom['clip']=='none',f'visible picker option {value}',geom)
        with page.expect_response(lambda r:r.request.method=='POST' and r.url.endswith('/sales/changeMode')):
            option.locator('a').click()
        expect(mode).to_have_value(value)
        expect(page.locator('[data-pos-register-status]')).to_be_hidden()

    expect(mode).to_have_value('sale')
    for width,height in ((1267,740),(390,844),(320,820)):
        page.set_viewport_size({'width':width,'height':height})
        for v in ('sale_quote','return','sale','return','sale_quote','sale'):
            choice(v)
        for v in ('sale_quote','return'):
            choice(v)
            page.goto(base+'/home')
            page.goto(base+'/sales')
            expect(mode).to_have_value('sale')
            check(True,f'{width}px empty {v} resets on re-entry')
        check(page.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),f'{width}px no page overflow')
    choice('sale_quote')
    page.locator('#item').fill('2000000000015')
    page.locator('#item').press('Enter')
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(1)
    page.goto(base+'/home');page.goto(base+'/sales')
    expect(mode).to_have_value('sale_quote')
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(1)
    check(True,'quote cart is preserved when re-entering')
    page.once('dialog',lambda d:d.accept())
    page.locator('#cancel_sale_button').click()
    expect(page.locator('#cart_contents .pos-sale-line')).to_have_count(0)
    expect(mode).to_have_value('sale')
    check(db('SELECT COUNT(*) FROM T_sales')==before,'mode changes create no sale')
    check(db('SELECT item_id,location_id,quantity FROM T_item_quantities ORDER BY item_id,location_id')==stock,'mode changes do not move stock')
    browser.close()
