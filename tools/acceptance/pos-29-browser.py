import importlib.util, os
from pathlib import Path
from playwright.sync_api import sync_playwright

fn=Path(__file__).resolve().with_name('pos-24.py')
spec=importlib.util.spec_from_file_location('pos24',fn)
m=importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

def mobile_review(item_name,source):
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-zygote','--disable-dev-shm-usage'])
        for width in [360,390,1280]:
            page=browser.new_page(viewport={'width':width,'height':915},has_touch=width<768,is_mobile=width<768)
            base=m.base
            page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
            page.goto(base+'/login')
            page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
            page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
            with page.expect_response(lambda r: r.url==base+'/login' and r.request.method=='POST'):
                page.locator('button[type=submit],input[type=submit]').first.click()
            routes=[
                ('items', '.pos-stock-catalog'),
                ('items/negativeStock','#negative-stock-report'),
                (f'items/inventoryDeficitPeriods?scope=closed&location={source}','.pos-stock-card-table'),
                ('quick_receipts','#quick-receipt-draft'),
                ('receivings/stockControl','.pos-stock-form'),
                ('receivings','.pos-stock-register'),
                ('reports','.pos-report-directory'),
                ('reports/inventory_summary','.pos-report-filter'),
                (f'inventorycosting?location={source}','.pos-stock-card-table'),
            ]
            for url,selector in routes:
                assert page.goto(base+'/'+url).ok,url
                node=page.locator(selector).first
                assert node.is_visible(),url
                if 'scope=closed' in url:
                    assert item_name in node.inner_text()
                    assert node.locator('.pos-stock-cell-label').first.is_visible()==(width<768)
                    assert node.evaluate('(e) => getComputedStyle(e).display')==('block' if width<768 else 'table')
                    page.emulate_media(media='print')
                    assert node.evaluate('(e) => getComputedStyle(e).display')=='table'
                    page.emulate_media(media='screen')
                if url=='receivings/stockControl':
                    assert page.locator('#inventory-as-of-form').is_visible()
                    assert page.locator('#inventory-as-of-result').is_hidden()
                if url=='quick_receipts':
                    assert node.locator('#quick-item-search').bounding_box()['height']>=44
                    assert node.locator('button[type=submit]').bounding_box()['height']>=44
                if url=='receivings':
                    page.locator('#add_item_form #item').fill('2000000000015')
                    page.locator('#add_item_form #item').press('Enter')
                    page.locator('#cart_contents .pos-stock-register-line').first.wait_for()
                    assert page.locator('#cart_contents input[name=quantity]').is_visible()
                    assert page.locator('#cart_contents [name=receiving_quantity]').is_visible()
                    assert page.locator('#cart_contents .pos-stock-register-line').first.evaluate('(e) => getComputedStyle(e).display')==('grid' if width<768 else 'table-row')
                if url=='reports':
                    assert node.locator('a.list-group-item').count()>0
                print(f'PASS actual stock route {url} on {width}px',flush=True)
            page.close()
        browser.close()

m.mobile_review=mobile_review
m.main()
