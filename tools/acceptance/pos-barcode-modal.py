"""Barcode overlay: real selected items, no popup until requested PDF, responsive and read-only."""
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

base = os.environ['POS_URL'].rstrip('/')
assert os.environ['POS_ACCEPTANCE_DATABASE'] == 'ospos_demo'
assert urlsplit(base).hostname in ('127.0.0.1', 'localhost')

def sql(query):
    return subprocess.check_output([os.environ['POS_DB_CLI'], '-N', '-B', '-e', query], text=True).strip()

before = sql('CHECKSUM TABLE ospos_items,ospos_item_quantities')
ids = sql("SELECT item_id FROM ospos_items WHERE item_number='2000000000015'")
assert ids.isdigit()
with sync_playwright() as p, tempfile.TemporaryDirectory() as temp:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                               args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width':width,'height':900}, has_touch=width == 390, is_mobile=width == 390,
                                  service_workers='block', accept_downloads=True)
        page = ctx.new_page()
        errors, external = [], []
        page.on('pageerror', lambda err: errors.append((page.url, str(err), err.stack)))
        def route(r):
            if urlsplit(r.request.url).netloc == urlsplit(base).netloc or r.request.url.startswith(('blob:', 'data:')):
                r.continue_()
            else:
                external.append(urlsplit(r.request.url).netloc)
                r.abort()
        ctx.route('**/*', route)
        page.goto(base+'/login')
        page.locator('#input-username').fill(os.environ['POS_TEST_USERNAME'])
        page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: urlsplit(url).path.rstrip('/') == '/home')
        page.goto(base+'/items')
        selector = f'#table tr[data-uniqueid="{ids}"] input[type=checkbox]'
        expect(page.locator(selector)).to_be_visible(timeout=20000)
        expect(page.locator('#generate_barcodes')).to_be_disabled()
        page.locator(selector).check()
        expect(page.locator('#generate_barcodes')).to_be_enabled()
        page.locator('#generate_barcodes').click()
        modal = page.locator('#pos-barcode-modal')
        expect(modal).to_be_visible()
        expect(modal.locator('[data-download]')).to_have_attribute('href', re.compile(r'^blob:'), timeout=30000)
        expect(modal.locator('[data-preview]')).to_be_visible()
        assert modal.locator('.barcode-preview-label').count() >= 1
        assert len(ctx.pages) == 1 and urlsplit(page.url).path.rstrip('/') == '/items'
        assert modal.locator('.modal-dialog').evaluate('(el) => el.getBoundingClientRect().width <= innerWidth + 1')
        with page.expect_download() as d:
            modal.locator('[data-download]').click()
        pdf = Path(temp) / f'labels-{width}.pdf'
        d.value.save_as(pdf)
        assert pdf.read_bytes().startswith(b'%PDF')
        print_href = modal.locator('[data-open]').get_attribute('href')
        assert print_href and print_href.startswith('blob:')
        modal.locator('.modal-footer button').click()
        expect(modal).not_to_be_visible()
        expect(modal.locator('#barcode-sheet')).to_have_count(0)
        expect(page.locator(selector)).to_be_checked()
        # Reopen same selection and produce a fresh blob (the old one is revoked).
        page.locator('#generate_barcodes').click()
        expect(modal.locator('[data-download]')).to_have_attribute('href', re.compile(r'^blob:'), timeout=30000)
        assert modal.locator('[data-download]').get_attribute('href') != print_href
        # Existing print action remains a normal explicit PDF-viewer link.
        assert modal.locator('[data-open]').get_attribute('target') == '_blank'
        modal.locator('.modal-footer button').click()
        expect(modal).not_to_be_visible()
        assert not external and not errors, (external, errors)
        print(f'PASS {width}: same-page responsive label modal, offline actual PDF, selection retained, reopen, print link, no JavaScript errors', flush=True)
        ctx.close()
    # Original URL remains valid for legacy bookmarks, without needing the table.
    ctx = browser.new_context()
    page = ctx.new_page()
    page.goto(base+'/login')
    page.fill('#input-username',os.environ['POS_TEST_USERNAME'])
    page.fill('input[name=password]',os.environ['POS_TEST_PASSWORD'])
    page.click('#submit-button')
    page.wait_for_url(lambda url: urlsplit(url).path.rstrip('/') == '/home')
    page.goto(base+'/items/generateBarcodes/'+ids)
    expect(page.locator('[data-download]')).to_have_attribute('href',re.compile(r'^blob:'),timeout=30000)
    page.goto(base+'/items/generateBarcodes/'+ids+':99999999')
    expect(page.locator('[data-status]')).to_have_class(re.compile(r'is-error'),timeout=30000)
    expect(page.locator('[data-download]')).to_have_attribute('aria-disabled','true')
    print('PASS standalone route and incomplete selection fail closed', flush=True)
    ctx.close()
    browser.close()
assert before == sql('CHECKSUM TABLE ospos_items,ospos_item_quantities')
print('PASS read-only barcode generation preserves item and stock checksums', flush=True)
