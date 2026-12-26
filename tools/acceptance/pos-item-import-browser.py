"""Actual download, edit and upload of an Arabic workbook in a disposable POS."""
import os
import re
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

import openpyxl
from playwright.sync_api import sync_playwright, expect

base = os.environ['POS_URL'].rstrip('/')
assert re.fullmatch(r'http://127\.0\.0\.1:81[0-9]{2}', base)
assert os.environ['POS_ACCEPTANCE_DATABASE'] == 'ospos_demo'

with sync_playwright() as p, tempfile.TemporaryDirectory() as tmp:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                args=['--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width': width, 'height': 900}, has_touch=width == 390,
                                  is_mobile=width == 390, service_workers='block', accept_downloads=True)
        external = []
        errors = []
        def route(r):
            if urlsplit(r.request.url).netloc == urlsplit(base).netloc or r.request.url.startswith(('blob:', 'data:')):
                r.continue_()
            else:
                external.append(urlsplit(r.request.url).netloc)
                r.abort()
        ctx.route('**/*', route)
        page = ctx.new_page()
        page.on('pageerror', lambda err: errors.append(str(err)))
        page.goto(base + '/login')
        page.locator('#input-username').fill('admin')
        page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: urlsplit(url).path.rstrip('/') == '/home')
        page.goto(base + '/items', wait_until='load')
        page.locator('button[data-href="items/csvImport"]').click()
        expect(page.locator('#item_import_template')).to_be_visible()
        with page.expect_download() as download:
            page.locator('#item_import_template').click()
        file = Path(tmp) / f'template-{width}.xlsx'
        download.value.save_as(file)
        wb = openpyxl.load_workbook(file)
        ws = wb.active
        assert ws.sheet_view.rightToLeft
        labels = {cell.value: cell.column for cell in ws[1]}
        assert {'اسم الصنف', 'الباركود', 'التصنيف', 'سعر البيع'} <= set(labels)
        assert ws.cell(2, labels['الباركود']).number_format == '@'
        barcode = f'000123456789{width}'
        name = f'صنف استيراد تجربة {width}'
        for key, val in {'اسم الصنف': name, 'الباركود': barcode, 'التصنيف': 'ألبان',
                         'سعر التكلفة': 200, 'سعر البيع': 300}.items():
            ws.cell(2, labels[key]).value = val
        for key in labels:
            if key.startswith('الكمية في: '):
                ws.cell(2, labels[key]).value = 5
        # First reject a numerical barcode without contacting import endpoint.
        ws.cell(2, labels['الباركود']).value = 123
        bad = Path(tmp) / f'bad-{width}.xlsx'
        wb.save(bad)
        page.locator('#file_path').set_input_files(bad)
        page.locator('.modal #submit').click()
        expect(page.locator('.modal #error_message_box')).to_contain_text('الباركود')
        expect(page.locator('.modal #submit')).to_be_enabled()
        ws.cell(2, labels['الباركود']).value = barcode
        wb.save(file)
        page.locator('#file_path').set_input_files(file)
        with page.expect_response(lambda r: '/items/importCsvFile' in r.url and r.request.method == 'POST') as response:
            page.locator('.modal #submit').click()
        result = response.value.json()
        assert result['success'], result
        expect(page.locator('#item_import_template')).not_to_be_visible()
        # Verify using the actual database on which this isolated web server runs.
        import subprocess
        sql = "SELECT item_number,unit_price FROM ospos_items WHERE item_number='" + barcode + "'"
        data = subprocess.check_output([os.environ['POS_DB_CLI'], '-N', '-e', sql], text=True).strip()
        number, price = data.split()
        assert number == barcode and float(price) == 300, data
        assert not external and not errors, (external, errors)
        print(f'PASS {width}: download RTL XLSX, text barcode, edit, reject non-text barcode, retry, import and database check offline', flush=True)
        ctx.close()
    browser.close()
