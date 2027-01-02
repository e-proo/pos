"""Download, edit and import both Arabic workbook templates on a disposable POS."""
import os
import re
import subprocess
import tempfile
from uuid import uuid4
from pathlib import Path
from urllib.parse import urlsplit

import openpyxl
from playwright.sync_api import sync_playwright, expect

base = os.environ['POS_URL'].rstrip('/')
assert re.fullmatch(r'http://127\.0\.0\.1:81[0-9]{2}', base)
schema=os.environ['POS_ACCEPTANCE_DATABASE']; assert schema=='ospos_demo' or schema.startswith(('pos_import_','pos_units_'))

def sql(query):
    return subprocess.check_output([os.environ['POS_DB_CLI'], '-N', '-B', '-e', query], text=True).strip()

assert sql('SELECT DATABASE()') == schema
with sync_playwright() as p, tempfile.TemporaryDirectory() as tmp:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                args=['--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width': width, 'height': 900}, has_touch=width == 390,
                                  is_mobile=width == 390, service_workers='block', accept_downloads=True)
        external = []
        errors = []
        posts = []
        def route(r):
            if urlsplit(r.request.url).netloc == urlsplit(base).netloc or r.request.url.startswith(('blob:', 'data:')):
                r.continue_()
            else:
                external.append(urlsplit(r.request.url).netloc)
                r.abort()
        ctx.route('**/*', route)
        page = ctx.new_page()
        page.on('pageerror', lambda err: errors.append(str(err)))
        page.on('request', lambda req: posts.append(req.url) if '/items/importCsvFile' in req.url and req.method == 'POST' else None)
        page.goto(base + '/login')
        page.locator('#input-username').fill('admin')
        page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: urlsplit(url).path.rstrip('/') == '/home')
        page.goto(base + '/items', wait_until='load')
        assert '?v=' in page.locator('script[src*="js/pos-item-import.js"]').get_attribute('src')

        def open_import():
            page.locator('button[data-href="items/csvImport"]').click()
            expect(page.locator('#item_import_template')).to_be_visible()

        def download(selector, file, suffix):
            with page.expect_download() as d:
                page.locator(selector).click()
            assert suffix in d.value.suggested_filename
            d.value.save_as(file)
            wb = openpyxl.load_workbook(file)
            assert wb.active.sheet_view.rightToLeft
            return wb, wb.active, {cell.value: cell.column for cell in wb.active[1]}

        def submit(file, success=True, error=None):
            before = sql('SELECT COUNT(*) FROM ospos_items')
            page.locator('#file_path').set_input_files([])
            page.locator('#file_path').set_input_files(file)
            review = page.locator('.modal:visible [data-import-review]')
            if success:
                expect(review).to_have_attribute('data-state', 'ready')
                assert sql('SELECT COUNT(*) FROM ospos_items') == before, 'Preview must not save rows'
                with page.expect_response(lambda r: '/items/importCsvFile' in r.url and r.request.method == 'POST', timeout=15000) as response:
                    page.locator('.modal:visible #submit').click()
                result = response.value.json()
                assert result['success'], result
                expect(review).to_have_attribute('data-state','complete')
                page.locator('.modal:visible #submit').click()
                expect(page.locator('#item_import_template')).not_to_be_visible()
            else:
                expect(review).to_have_attribute('data-state','blocked')
                expect(review).to_contain_text(error)
                expect(page.locator('.modal:visible #submit')).to_be_disabled()
                assert sql('SELECT COUNT(*) FROM ospos_items') == before

        open_import()
        expect(page.locator('#item_import_template_full')).to_be_visible()
        assert page.locator('.modal:visible .modal-dialog').evaluate('(el) => el.getBoundingClientRect().width <= innerWidth + 1')
        if width == 390 and os.environ.get('POS_IMPORT_SCREENSHOT'):
            page.wait_for_timeout(350)
            page.screenshot(path=os.environ['POS_IMPORT_SCREENSHOT'], animations='disabled')
        short = Path(tmp) / f'short-{width}.xlsx'
        wb, ws, labels = download('#item_import_template', short, 'المختصر')
        assert list(labels)[:5] == ['اسم الصنف','التصنيف','سعر التكلفة','تكلفة الوحدة الأساسية (ريال سعودي)','سعر البيع']
        locations = [key for key in labels if key.startswith('الكمية في: ')]
        assert set(labels) == set(['اسم الصنف','التصنيف','سعر التكلفة','سعر البيع','الباركود','تكلفة الوحدة الأساسية (ريال سعودي)','وحدة المخزون الأساسية','الوحدة 1 - الاسم','الوحدة 1 - عدد وحدات الأساس','الوحدة 1 - سعر البيع','الوحدة 1 - الباركود'] + locations)
        assert ws.cell(2, labels['الباركود']).number_format == '@'
        token=uuid4().hex[:8]
        name = f'صنف مختصر بلا باركود {width} {token}'
        second = f'صنف مختصر بباركود {width} {token}'
        barcode = f'000123456789{width}{token}'
        for row, item, code in [(2,name,None),(3,second,barcode)]:
            for key, val in {'اسم الصنف': item, 'الباركود': code, 'التصنيف': 'ألبان',
                             'سعر التكلفة': 200, 'سعر البيع': 300}.items():
                ws.cell(row, labels[key]).value = val
            for key in locations:
                ws.cell(row, labels[key]).value = 5 if row == 3 else None
        # Invalid required cells and duplicates are listed before any write.
        ws.cell(2,labels['سعر التكلفة']).value = None
        wb.save(short)
        submit(short, False, 'الصف 2')
        ws.cell(2,labels['سعر التكلفة']).value = 200
        ws.cell(2,labels['الباركود']).value = barcode
        wb.save(short)
        submit(short, False, 'الباركود مكرر')
        ws.cell(2,labels['الباركود']).value = None
        wb.save(short)
        submit(short)
        first = sql(f"SELECT item_id,IFNULL(item_number,''),cost_price,unit_price FROM ospos_items WHERE name='{name}'").split('\t')
        other = sql(f"SELECT item_id,item_number,cost_price,unit_price FROM ospos_items WHERE name='{second}'").split('\t')
        first_id, second_id = int(first[0]), int(other[0])
        assert first_id > 0 and second_id > 0 and first_id != second_id and first[1] == '' and other[1] == barcode
        assert [float(n) for n in first[2:]] == [200, 300]
        assert [float(n) for n in other[2:]] == [200, 300]
        assert float(sql(f'SELECT SUM(quantity) FROM ospos_item_quantities WHERE item_id={first_id}')) == 0
        assert float(sql(f'SELECT SUM(quantity) FROM ospos_item_quantities WHERE item_id={second_id}')) == 5 * len(locations)
        # A conflicting existing barcode shows the original item, and a
        # downloadable report identifies the exact row without modifying stock.
        open_import()
        submit(short, False, 'الباركود مستخدم في النظام')
        review = page.locator('.modal:visible [data-import-review]')
        expect(review.locator('[data-review-list]')).to_contain_text(second)
        expect(review.locator('[data-review-list]')).to_contain_text(barcode)
        with page.expect_download() as issues:
            review.locator('[data-review-download]').click()
        report_file = Path(tmp) / f'issues-{width}.xlsx'
        issues.value.save_as(report_file)
        report = openpyxl.load_workbook(report_file).active
        assert any(str(row[2]) == barcode and row[0] == 3 for row in list(report.values)[1:])
        assert report.sheet_view.rightToLeft
        page.locator('.modal:visible .close').click()
        expect(page.locator('#item_import_template')).not_to_be_visible()
        # The comprehensive template is directly accessible and retains editing capability.
        open_import()
        expect(page.locator('#item_import_template_full')).to_be_visible()
        full = Path(tmp) / f'full-{width}.xlsx'
        wb, ws, labels = download('#item_import_template_full', full, 'الكامل')
        assert {'معرف الصنف','معرف المورد','اسم الضريبة الأولى','رمز HSN','الباركود','اسم الصنف'} <= set(labels)
        ws.cell(2,labels['معرف الصنف']).value = first_id
        ws.cell(2,labels['اسم الصنف']).value = name
        ws.cell(2,labels['سعر البيع']).value = 350
        for key in labels:
            if key.startswith('الكمية في: '):
                ws.cell(2,labels[key]).value = None
        wb.save(full)
        submit(full)
        assert float(sql(f'SELECT unit_price FROM ospos_items WHERE item_id={first_id}')) == 350
        assert int(sql(f"SELECT COUNT(*) FROM ospos_items WHERE name='{name}'")) == 1
        assert not external and not errors, (external, errors)
        print(f'PASS {width}: two templates, RTL, exact short headers, blank barcode, auto IDs, zero/5 stock, row errors, full update without duplicate, offline', flush=True)
        ctx.close()
    browser.close()
