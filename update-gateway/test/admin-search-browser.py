"""Large disposable gateway fixtures, not production or hardware evidence."""
from playwright.sync_api import sync_playwright, expect
from pathlib import Path
import os

output = Path(os.getenv('POS_ADMIN_TEST_OUTPUT', '/tmp/pos-admin-search-next'))
output.mkdir(parents=True, exist_ok=True)

with sync_playwright() as p:
    browser = p.chromium.launch(**({'executable_path': os.environ['POS_TEST_CHROMIUM']} if os.getenv('POS_TEST_CHROMIUM') else {}), args=['--no-sandbox'])
    context = browser.new_context(ignore_https_errors=True, viewport={'width': 1366, 'height': 900})
    page = context.new_page()
    errors, outside = [], []
    origins = ['https://127.0.0.1:19489', 'https://127.0.0.1:19490']
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('request', lambda r: outside.append(r.url) if not any(r.url.startswith(origin+'/') for origin in origins) else None)

    def search(prefix, query):
        page.fill('#'+prefix+'Search', query)
        page.click('#'+prefix+'Find')

    def assert_page(prefix, num):
        expect(page.locator('#'+prefix+'Page')).to_have_text('الصفحة '+str(num))
        expect(page.locator('#'+prefix+'Find')).to_be_enabled()

    def assert_count(table, n):
        expect(page.locator('#'+table+' tr')).to_have_count(n)

    page.goto(origins[0]+'/admin')
    page.fill('#token', 'a'*64)
    page.click('#connect')
    expect(page.locator('#workspace')).to_be_visible()
    assert_count('customers', 50)
    page.click('#moreCustomers')
    assert_page('customer', 2)
    expect(page.locator('#customers')).to_contain_text('zz-last')
    page.click('#customerPrev')
    assert_page('customer', 1)
    assert_count('customers', 50)
    search('customer', 'zz-')
    expect(page.locator('#customers')).to_contain_text('zz-last')
    assert_count('customers', 1)
    expect(page.locator('#customerPrev')).to_be_hidden()
    expect(page.locator('#moreCustomers')).to_be_hidden()
    page.locator('#customers tr').get_by_role('button', name='الأجهزة').click()
    expect(page.locator('#devicePanel')).to_be_visible()
    assert_count('devices', 100)
    page.click('#moreDevices')
    assert_page('device', 2)
    assert_count('devices', 5)
    page.click('#devicePrev')
    assert_page('device', 1)
    assert_count('devices', 100)
    search('device', 'zz-device-104')
    expect(page.locator('#devices tr[data-device="zz-device-104"]')).to_be_visible()
    assert_count('devices', 1)
    page.set_viewport_size({'width': 320, 'height': 844})
    expect(page.locator('#deviceSearch')).to_be_visible()
    assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
    page.screenshot(path=str(output/'admin-search-mobile.png'), full_page=True)
    page.click('#deviceClear')
    assert_count('devices', 100)
    page.click('#supportCustomersNav')
    expect(page.locator('#customerSearch')).to_have_value('zz-')
    page.click('#customerClear')
    assert_count('customers', 50)
    page.click('#logout')
    expect(page.locator('#customerSearch')).to_have_value('')
    expect(page.locator('#deviceSearch')).to_have_value('')

    page.goto(origins[1]+'/admin')
    page.select_option('#role', 'owner')
    page.fill('#token', 'f'*64)
    page.click('#connect')
    expect(page.locator('#ownerWorkspace')).to_be_visible()
    assert_count('ownerCustomers', 50)
    page.click('#ownerMore')
    assert_page('ownerCustomer', 2)
    expect(page.locator('#ownerCustomers')).to_contain_text('stg-customer-zz-last')
    page.click('#ownerCustomerPrev')
    assert_page('ownerCustomer', 1)
    search('ownerCustomer', 'stg-customer-zz-')
    expect(page.locator('#ownerCustomers')).to_contain_text('stg-customer-zz-last')
    assert_count('ownerCustomers', 1)
    page.screenshot(path=str(output/'owner-search-mobile.png'), full_page=True)
    assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
    search('ownerCustomer', '%')
    expect(page.locator('#notice')).to_contain_text('استخدم بداية المعرف')
    assert_count('ownerCustomers', 1)
    page.click('#ownerCustomerClear')
    assert_count('ownerCustomers', 50)
    page.click('#ownerLogout')
    expect(page.locator('#ownerCustomerSearch')).to_have_value('')
    assert page.evaluate('localStorage.length===0&&sessionStorage.length===0')
    assert not errors, errors
    assert not outside, outside
    browser.close()
    print('PASS: large support/owner fixtures, previous/next, scoped server-side customer/device search, clear, invalid input, 320px width, no browser persistence or external requests.')
