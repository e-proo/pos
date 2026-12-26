#!/usr/bin/env python3
"""Test explicit foreign-cost reuse on new/edit item forms, without changing real data."""
import os
import re
import subprocess
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ['POS_URL'].rstrip('/')
assert re.fullmatch(r'http://127\.0\.0\.1:81[0-9]{2}', base)
assert os.environ['POS_ACCEPTANCE_DATABASE'] == 'ospos_demo'

def sql(query):
    return subprocess.check_output([os.environ['POS_DB_CLI'], '-N', '-e', query], text=True).strip()

assert sql('SELECT DATABASE()') == 'ospos_demo'
sql("UPDATE ospos_app_config SET value='1' WHERE `key`='multi_pack_enabled'")
# Cache was populated by seeding; clear only the synthetic test cache.
subprocess.run([os.environ['POS_PHP'], 'spark', 'cache:clear'], check=True, stdout=subprocess.DEVNULL)

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                args=['--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width': width, 'height': 900}, has_touch=width == 390,
                                  is_mobile=width == 390, service_workers='block')
        external = []
        errors = []
        def route(request):
            if urlsplit(request.request.url).netloc == urlsplit(base).netloc or request.request.url.startswith(('blob:', 'data:')):
                request.continue_()
            else:
                external.append(urlsplit(request.request.url).netloc)
                request.abort()
        ctx.route('**/*', route)
        page = ctx.new_page()
        page.on('pageerror', lambda err: errors.append(str(err)))
        page.goto(base + '/login')
        page.locator('#input-username').fill(os.environ['POS_TEST_USERNAME'])
        page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: urlsplit(url).path.rstrip('/') == '/home')
        page.goto(base + '/items')
        page.locator('button[data-href="items/view"]').click()
        editor = page.locator('#item_form')
        foreign = editor.locator('#fx_card_cost')
        local = editor.locator('#cost_price')
        retail = editor.locator('#unit_price')
        pack = editor.locator('#qty_per_pack')
        button = editor.locator('#fx_card_apply')
        notice = editor.locator('#fx_card_applied')
        currency = editor.locator('#fx_card_currency')
        output = editor.locator('#fx_card_result')
        expect(foreign).to_be_visible()
        local.fill('150')
        retail.fill('2000')
        pack.fill('1')
        foreign.fill('٠٫٧٠')
        expect(output).to_contain_text('315')
        expect(button).to_contain_text('315')
        expect(local).to_have_value('150')
        button.click()
        expect(local).to_have_value('315')
        expect(retail).to_have_value('2000')
        expect(notice).to_be_visible()
        expect(button).to_be_hidden()
        expect(notice).to_be_hidden(timeout=4500)
        foreign.fill('bad')
        expect(button).to_be_hidden()
        expect(local).to_have_value('315')
        foreign.fill('')
        expect(button).to_be_hidden()
        foreign.fill('2')
        card = editor.locator('[data-fx-card]')
        sar_rate = card.get_attribute('data-rate-sar')
        card.evaluate("(el) => { el.dataset.rateSar = ''; }")
        foreign.fill('2.1')
        expect(button).to_be_hidden()
        expect(output).to_contain_text('لا يوجد سعر صرف')
        expect(local).to_have_value('315')
        card.evaluate("(el, rate) => { el.dataset.rateSar = rate; }", sar_rate)
        foreign.fill('2')
        pack.fill('0')
        expect(button).to_be_hidden()
        pack.fill('3')
        expect(button).to_contain_text('300')
        expect(local).to_have_value('315')
        button.click()
        expect(local).to_have_value('300')
        currency.select_option('USD')
        foreign.fill('1')
        expect(button).to_contain_text('483.33')
        expect(local).to_have_value('300')
        button.click()
        expect(local).to_have_value('483.33')
        expect(retail).to_have_value('2000')
        # save only after clicking the normal form save button; no auto mutation
        name = f'صنف اعتماد سعر تجربة {width}'
        barcode = f'0000450{width}'
        assert sql("SELECT COUNT(*) FROM ospos_items WHERE item_number='" + barcode + "'") == '0'
        editor.locator('#name').fill(name)
        editor.locator('#item_number').fill(barcode)
        editor.locator('#category').fill('اختبار')
        editor.locator('#reorder_level').fill('0')
        editor.locator('#receiving_quantity').fill('1')
        for q in editor.locator('input[name^="quantity_"]').all():
            q.fill('0')
        with page.expect_response(lambda r: '/items/save' in r.url and r.request.method == 'POST') as response:
            page.locator('.modal #submit').click()
        data = response.value.json()
        assert data['success'], data
        item_id = int(data['id'])
        saved = sql(f"SELECT cost_price,unit_price,qty_per_pack FROM ospos_items WHERE item_id={item_id}").split()
        assert [float(x) for x in saved] == [483.33, 2000, 3], saved
        # Reopen actual edit modal. Explicitly applying SAR must not change retail.
        page.goto(base + '/items')
        page.locator(f'a[href$="/items/view/{item_id}"]').click()
        expect(foreign).to_have_value('1')
        expect(local).to_have_value('483.33')
        currency.select_option('SAR')
        foreign.fill('2')
        expect(button).to_contain_text('300')
        button.click()
        expect(local).to_have_value('300')
        expect(retail).to_have_value(re.compile(r'^2,?000$'))
        assert float(sql(f"SELECT cost_price FROM ospos_items WHERE item_id={item_id}")) == 483.33
        with page.expect_response(lambda r: '/items/save' in r.url and r.request.method == 'POST') as response:
            page.locator('.modal #submit').click()
        data = response.value.json()
        assert data['success'], data
        assert float(sql(f"SELECT cost_price FROM ospos_items WHERE item_id={item_id}")) == 300
        assert float(sql(f"SELECT unit_price FROM ospos_items WHERE item_id={item_id}")) == 2000
        assert not external and not errors, (external, errors)
        print(f'PASS {width}: SAR/USD explicit apply, Arabic digits, invalid cost/pack, pack division & rounding, save and edit, retail unchanged offline', flush=True)
        ctx.close()
    browser.close()
