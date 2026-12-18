import os,re,subprocess
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright,expect
BASE=os.environ.get('POS_URL','http://127.0.0.1:8099').rstrip('/')
assert urlsplit(BASE).scheme == 'http' and urlsplit(BASE).hostname in {'localhost','127.0.0.1'}
CLI=os.environ.get('POS_DB_CLI','/tmp/pos-runtime/db')
SCHEMA=os.environ.get('POS_ACCEPTANCE_DATABASE','')
assert re.fullmatch(r'(?:pos|ospos)[_a-z0-9]*(?:test|p1|acceptance)[_a-z0-9]*', SCHEMA, re.I)
assert subprocess.check_output([CLI,'-NBe','SELECT DATABASE()'],text=True).strip() == SCHEMA
def db():
    q="SELECT (SELECT COUNT(*) FROM ospos_sales), (SELECT GROUP_CONCAT(CONCAT(i.item_number,':',q.quantity) ORDER BY i.item_number) FROM ospos_items i JOIN ospos_item_quantities q USING(item_id))"
    return subprocess.check_output([CLI,'-NBe',q],text=True).strip()
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),args=['--no-zygote','--disable-dev-shm-usage','--disable-breakpad','--disable-crash-reporter'])
    page=browser.new_page()
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(BASE+'/') else route.abort())
    page.goto(BASE+'/login')
    page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
    page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
    with page.expect_response(lambda r:r.url==BASE+'/login' and r.request.method=='POST'):
        page.locator('button[type=submit],input[type=submit]').first.click()
    page.goto(BASE+'/sales')
    page.wait_for_function("typeof jQuery !== 'undefined' && jQuery('#item').data('ui-autocomplete') != null")
    initial=db()
    for code,total,expected in [('2000000000015','200','TEST-P1-A'),('2000000000015','400','TEST-P1-A'),('2000000000022','1,000','TEST-P1-B'),('2000000000039','1,000','TEST-P1-B')]:
        field=page.locator('#item')
        field.fill('')
        field.press_sequentially(code)
        with page.expect_response(lambda r:r.url==BASE+'/sales/add' and r.request.method=='POST') as res:
            field.press('Enter')
        assert res.value.ok
        expect(page.locator('#cart_contents')).to_contain_text(expected)
        expect(page.locator('#sale_total')).to_contain_text(re.compile(total.replace(',','[,. ]?')))
        print('PASS browser keyboard scan',code,repr(page.locator('#sale_total').inner_text()))
    assert db()==initial
    if path := os.environ.get('POS_BARCODE_SCREENSHOT'):
        page.screenshot(path=path,full_page=True)
    print('PASS browser scanner emulation: valid barcodes, duplicate quantity and unknown rejection; no checkout performed; DB unchanged')
    browser.close()
