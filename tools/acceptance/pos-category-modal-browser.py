"""Focused browser regression: actual item-modal autocomplete code, local fixture API.

The controller test exercises the real database seed, API, and typed-category
save/reopen. This fixture isolates the original hidden barcode-modal problem
using the same local jQuery UI and Bootstrap Dialog dependencies as POS.
"""
import json
import os
import re
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

root = Path(__file__).resolve().parents[2]
modules = Path(os.environ.get('POS_NODE_MODULES', root / 'node_modules'))
chromium = os.environ.get('POS_CHROMIUM_EXECUTABLE')
view = (root / 'app/Views/items/form.php').read_text()
bulk = (root / 'app/Views/items/form_bulk.php').read_text()
manage = (root / 'app/Views/items/manage.php').read_text()
model = (root / 'app/Models/Attribute.php').read_text()
assert 'id="pos-barcode-modal"' in manage and 'class="modal-content"' in manage
seed = model.split('public function seedInitialProductCategories()', 1)[1]
labels = re.findall(r"'([^']+)'", seed.split('$categories = [', 1)[1].split('];', 1)[0])
assert len(labels) == 17 and len(set(labels)) == 17
# Take the actual JavaScript rather than duplicate its autocomplete options.
item_script = view.split('const itemModalContent =', 1)[1].split("$('a.fileinput-exists')", 1)[0]
item_script = 'const itemModalContent =' + item_script
bulk_script = 'const itemModalContent =' + bulk.split('const itemModalContent =', 1)[1].split('let confirm_message', 1)[0]
item_script = re.sub(r'<\?=\s*\'([^\']+)\'\s*\?>', r'/\1', item_script)
bulk_script = re.sub(r'<\?=\s*\'([^\']+)\'\s*\?>', r'/\1', bulk_script)
assert '<?' not in item_script and '<?' not in bulk_script

origin = 'http://pos-category.test'
markup = """<!doctype html><html lang="ar" dir="rtl"><head>
<meta name="viewport" content="width=device-width, initial-scale=1">
</head><body class="pos-modern">
<div id="pos-barcode-modal" class="modal fade" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-body"></div></div></div></div>
</body></html>"""
form = """<form id="item_form"><label for="category">التصنيف</label><div class="input-group">
<input id="category" name="category" class="form-control input-sm" autocomplete="off">
<span class="input-group-btn"><button id="category-options" type="button" class="btn btn-default">▼</button></span>
</div><input id="tax_category" name="tax_category"><input id="low_sell_item_name" name="low_sell_item_name">
<input type="hidden" name="tax_category_id"><input type="hidden" name="low_sell_item_id"></form>"""
style_files = [
    modules / 'bootstrap/dist/css/bootstrap.min.css',
    modules / 'jquery-ui-dist/jquery-ui.min.css',
    modules / 'bootstrap3-dialog/dist/css/bootstrap-dialog.min.css',
    root / 'public/css/bootstrap.autocomplete.css',
    root / 'public/css/pos-modern.css',
    root / 'public/css/pos-rtl.css',
]
script_files = [
    modules / 'jquery/dist/jquery.min.js',
    modules / 'bootstrap/dist/js/bootstrap.min.js',
    modules / 'bootstrap3-dialog/dist/js/bootstrap-dialog.min.js',
    modules / 'jquery-ui-dist/jquery-ui.min.js',
]

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=chromium, args=['--no-sandbox', '--disable-dev-shm-usage'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width': width, 'height': 768}, has_touch=width == 390)
        page = ctx.new_page()
        errors = []
        terms = []
        page.on('pageerror', lambda error: errors.append(str(error)))

        def route(r):
            path = urlsplit(r.request.url).path
            if r.request.url == origin + '/':
                r.fulfill(content_type='text/html', body=markup)
            elif path == '/items/suggestCategory':
                term = parse_qs(urlsplit(r.request.url).query, keep_blank_values=True).get('term', [''])[0]
                terms.append(term)
                r.fulfill(content_type='application/json', body=json.dumps([{'label': label} for label in labels if term in label]))
            else:
                r.abort()

        ctx.route('**/*', route)
        page.goto(origin + '/')
        for asset in style_files:
            page.add_style_tag(path=str(asset))
        for asset in script_files:
            page.add_script_tag(path=str(asset))
        page.evaluate('(form) => BootstrapDialog.show({title:"صنف جديد", message:$(form)})', form)
        page.evaluate('() => $.fx.off = true')
        expect(page.locator('#item_form')).to_be_visible()
        page.evaluate(item_script)
        field = page.locator('#category')
        button = page.locator('#category-options')
        visible_menu = page.locator('.bootstrap-dialog .modal-content .pos-category-suggestions')
        hidden_menu = page.locator('#pos-barcode-modal .ui-autocomplete')
        field.focus()
        expect(visible_menu).to_be_visible()
        expect(visible_menu.locator('.ui-menu-item')).to_have_count(17)
        assert set(visible_menu.locator('.ui-menu-item').all_text_contents()) == set(labels)
        assert hidden_menu.count() == 0
        field.evaluate("(el) => $(el).autocomplete('close')")
        expect(visible_menu).not_to_be_visible()
        # Explicit arrow opens all options even if the empty field was already focused.
        button.click()
        expect(visible_menu).to_be_visible()
        expect(visible_menu.locator('.ui-menu-item')).to_have_count(17)
        assert visible_menu.evaluate('(el) => el.scrollHeight > el.clientHeight')
        visible_menu.locator('.ui-menu-item').filter(has_text='القرطاسية').click()
        expect(field).to_have_value('القرطاسية')
        # Explicit arrow with a non-empty selection still shows all labels.
        button.click()
        expect(visible_menu.locator('.ui-menu-item')).to_have_count(17)
        field.fill('الألبان')
        expect(visible_menu.locator('.ui-menu-item')).to_have_count(1)
        expect(visible_menu.locator('.ui-menu-item')).to_have_text('الألبان والبيض')
        with page.expect_request(lambda req: req.url.startswith(origin + '/items/suggestCategory') and parse_qs(urlsplit(req.url).query).get('term') == ['تصنيف خاص']):
            field.fill('تصنيف خاص')
        expect(visible_menu).not_to_be_visible()
        field.blur()
        expect(field).to_have_value('تصنيف خاص')
        assert '' in terms and 'الألبان' in terms and 'تصنيف خاص' in terms
        assert not errors, errors
        page.evaluate('BootstrapDialog.closeAll()')
        page.locator('#item_form').wait_for(state='detached')
        # Bulk form uses the same hidden barcode modal and must scope its own menu.
        page.evaluate('(form) => BootstrapDialog.show({title:"تعديل أصناف", message:$(form)})', form)
        expect(page.locator('#item_form')).to_be_visible()
        page.evaluate(bulk_script)
        page.locator('#category').fill('الألبان')
        expect(visible_menu).to_be_visible()
        expect(visible_menu.locator('.ui-menu-item')).to_have_count(1)
        expect(visible_menu.locator('.ui-menu-item')).to_have_text('الألبان والبيض')
        assert hidden_menu.count() == 0 and not errors, errors
        print(f'PASS {width}: all 17 visible, scroll, arrow reopen, selection, typed input, bulk menu owner', flush=True)
        ctx.close()
    browser.close()
