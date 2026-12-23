#!/usr/bin/env python3
"""Actual responsive return review and bank-refund PDF; no real external transfers."""
import os
import re
import unicodedata
from pathlib import Path
from runpy import run_path
from tempfile import TemporaryDirectory
from subprocess import run
from playwright.sync_api import sync_playwright, expect

f=run_path(str(Path(__file__).with_name('pos-linked-return-settlement.py')))
h,id,returns,snapshot = (f[k] for k in ('h','id','returns','snapshot'))
before=snapshot()
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                              args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True, viewport={'width':390,'height':820},is_mobile=True,has_touch=True)
    errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((h.base+'/','blob:','data:')) else r.abort())
    page.goto(h.base+'/login')
    page.fill('#input-username','admin')
    page.fill('[name=password]','pointofsale')
    page.click('#submit-button')
    page.wait_for_url('**/home')
    page.goto(h.base+'/sales')
    page.locator('#mode_form select[name=mode]').select_option('return',force=True)
    expect(page.locator('[data-pos-register=sales]')).to_have_attribute('data-pos-mode','return')
    page.fill('#item',f'POS {id}')
    page.locator('#add_item_form').evaluate('(form)=>form.requestSubmit()')
    expect(page.locator('[data-return-credit]')).to_have_attribute('data-return-credit','300.00',timeout=15000)
    expect(page.locator('[data-return-refund]')).to_have_attribute('data-return-refund','700.00')
    for width in (320,390,1280):
        page.set_viewport_size({'width':width,'height':820})
        h.check(page.locator('#finish_sale_button').bounding_box()['height']>=44
                and page.locator('#return-channel').bounding_box()['height']>=44,
                f'{width}px touch-friendly settlement controls')
        h.check(page.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 2'),
                f'{width}px return register fits viewport')
    page.select_option('#return-channel','bank')
    expect(page.locator('#return-reference')).to_be_visible()
    expect(page.locator('#return-reference')).to_have_attribute('required','')
    page.fill('#return-reference','BROWSER-TEST-ONLY')
    page.check('[name=return_confirmed]')
    page.select_option('#return-channel','cash')
    expect(page.locator('#return-reference')).to_be_hidden()
    expect(page.locator('[name=return_confirmed]')).not_to_be_checked()
    page.click('#finish_sale_button')
    expect(page.locator('[data-return-refund]')).to_be_visible()
    h.check(snapshot()==before,'missing confirmation blocks browser submission without writes')
    # Inspect the real generated PDF for the committed synthetic mixed bank refund.
    page.goto(h.base+f'/sales/receipt/{returns[2]}')
    link=page.locator('[data-receipt-download]')
    expect(link).to_have_attribute('href',re.compile(r'^blob:'))
    with TemporaryDirectory() as out:
        with page.expect_download() as event: link.click()
        path=Path(out)/'bank-return.pdf';event.value.save_as(str(path))
        raw=run(['pdftotext','-layout',str(path),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
        h.check('RETURN-BANK-500' in text and '400' in text and '100' in text
                and 'المديونية' in text and 'البنوك' in text,
                'actual Arabic bank-refund PDF contains debt reduction, bank value and transfer reference',text)
    browser.close()
    h.check(not errors and snapshot()==before,'responsive preview and historical printing produce no writes or browser errors',errors)
