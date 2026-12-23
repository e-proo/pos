#!/usr/bin/env python3
"""Browser checks for POS-42; run after pos-42-bank-collections on the same local fixture."""
import os
import re
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

cfg = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, db, check = (cfg[k] for k in ('base','db','check'))
origin = urlsplit(base)
check(origin.scheme == 'http' and origin.hostname in ('localhost','127.0.0.1')
      and re.fullmatch(r'pos_[a-z0-9_]*test[a-z0-9_]*', cfg['schema'])
      and db('SELECT DATABASE()') == [[cfg['schema']]], 'browser fixture is isolated')
opening_id, paid = db("SELECT o.opening_id,SUM(receipt.amount) FROM T_customer_opening_balances o "
                      "JOIN T_customer_collection_receipts receipt USING(opening_id) "
                      "WHERE o.source_ref='BANK-OPEN-FIXTURE' GROUP BY o.opening_id")[0]
check(paid == '14000.00', 'bank integration fixture is in the expected state')
login = cfg['request']('login')
cfg['post']('login', {'username':'admin','password':'pointofsale'}, login)
collection = base + f'/collections/opening/{opening_id}'

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                         args=['--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    context = browser.new_context(service_workers='block')
    context.add_cookies([{'name':cookie.name, 'value':cookie.value, 'url':base} for cookie in cfg['cookie']])

    def local_only(route):
        url = urlsplit(route.request.url)
        if url.scheme != origin.scheme or url.hostname != origin.hostname or url.port not in (None, origin.port):
            route.abort()
        elif url.port != origin.port or route.request.method == 'POST':
            # The PHP fixture's generated URLs may omit the nonstandard loopback port.
            corrected = url._replace(netloc=origin.netloc).geturl()
            response = route.fetch(url=corrected, max_redirects=0)
            headers = response.headers
            if 'location' in headers:
                location = urlsplit(headers['location'])
                if location.hostname == origin.hostname and location.port is None:
                    headers['location'] = location._replace(netloc=origin.netloc).geturl()
            route.fulfill(response=response, headers=headers)
        else:
            route.continue_()

    context.route('**/*', local_only)
    page = context.new_page()
    for width in (320, 390, 1280):
        page.set_viewport_size({'width':width, 'height':850})
        check(page.goto(collection).ok, f'Arabic collection opens at {width}px')
        fields = page.locator('#collection-bank-fields')
        method = page.locator('#collection-channel')
        expect(method).to_have_value('cash')
        expect(fields).to_be_hidden()
        method.select_option('bank')
        expect(fields).to_be_visible()
        expect(page.locator('#collection-reference')).to_have_js_property('required', True)
        expect(page.locator('[name=confirmed_received]')).to_have_js_property('required', True)
        expect(page.locator('html')).to_have_attribute('dir', 'rtl')
        check(page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'),
              f'bank fields fit RTL viewport at {width}px')
        method.select_option('cash')
        expect(fields).to_be_hidden()
        expect(page.locator('#collection-reference')).to_be_disabled()
    page.set_viewport_size({'width':390, 'height':850})
    method.select_option('bank')
    page.locator('#collection-reference').fill('محفظة-POS42-25')
    page.locator('[name=confirmed_received]').check()
    page.locator('#collection-amount').fill('25')
    expect(page.locator('#collection-projected-amount')).to_have_text('5975.00')
    # Keep the fixture form submission and ensuing redirect on the loopback origin.
    page.locator('#customer-collection-form').evaluate('(form, url) => { form.action = url; }', collection)
    with page.expect_response(lambda r: r.url == collection and r.request.method == 'POST') as submission:
        page.locator('#customer-collection-form button[type=submit]').click()
    check(submission.value.status == 303, 'bank collection redirects to its saved receipt')
    page.wait_for_url(f'{base}/collections/receipt/*')
    expect(page.locator('.pos-credit-detail')).to_contain_text('محفظة-POS42-25')
    expect(page.locator('.pos-credit-detail')).to_contain_text('5975.00')
    page.emulate_media(media='print')
    expect(page.locator('.pos-credit-receipt button')).to_be_hidden()
    check(page.pdf().startswith(b'%PDF-'), 'Arabic bank receipt renders for print')
    check(db(f"SELECT channel,amount,balance_after FROM T_customer_collection_receipts "
             f"WHERE opening_id={opening_id} AND reference_code='محفظة-POS42-25'") == [['bank','25.00','5975.00']],
          'browser submission records the expected bank receipt')
    browser.close()
