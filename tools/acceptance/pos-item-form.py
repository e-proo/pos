#!/usr/bin/env python3
"""Actual mobile/desktop item editor and ready-made measurement choices; disposable DB only."""
import os
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, request, post, json_ok, fdata, check = (h[x] for x in ('db', 'request', 'post', 'json_ok', 'fdata', 'check'))
base, schema = h['base'], h['schema']
check(schema.startswith('pos_item_form_') and h['urlsplit'](base).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[schema]], 'isolated item form database')
check(db('SELECT COUNT(*) FROM T_items') == [['0']], 'clean inventory')
post('login', {'username': 'admin', 'password': 'pointofsale'}, request('login'))


def locale(language):
    page = request('config')
    fields = fdata(page, 'locale_config_form')
    fields.update(language=language, number_locale='en_US', currency_code='YER', currency_symbol='ر.ي',
                  currency_decimals='0', quantity_decimals='0', tax_decimals='2', cash_decimals='0', timezone='Asia/Aden')
    fields.pop('date_or_time_format', None)
    json_ok(post('config/saveLocale', fields, page), 'locale ' + language)


def screenshot(page, key):
    if os.environ.get(key):
        page.screenshot(path=os.environ[key], animations='disabled')


with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                               args=['--no-sandbox', '--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    for language, name, carton, dozen, gram, custom in [
        ('ar-EG:arabic', 'ماء تجريبي', 'كرتون', 'دزينة', 'جرام', 'صندوق خاص'),
        ('en:english', 'Water fixture', 'Carton', 'Dozen', 'Gram', 'Custom box'),
    ]:
        locale(language)
        page = browser.new_page(viewport={'width': 1280, 'height': 900})
        page.set_default_timeout(15000)
        errors = []
        posts = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.on('request', lambda req: posts.append(req.url) if '/items/save/' in req.url and req.method == 'POST' else None)
        page.route('**/*', lambda route: route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
        page.goto(base+'/login')
        page.fill('#input-username', 'admin')
        page.fill('[name=password]', 'pointofsale')
        page.click('#submit-button')
        page.wait_for_url('**/home')
        page.goto(base+'/items')
        page.locator('.modal-dlg[data-href="items/view"]').click()
        form = page.locator('.modal:visible #item_form')
        expect(form).to_be_visible()
        check(form.locator('.pos-form-card').count() >= 4, language+' shared full-form groups')
        check(not form.locator('.pos-item-advanced').evaluate('e=>e.open'), language+' optional details collapsed by default')
        form.locator('.pos-item-advanced>summary').click()
        expect(form.locator('[name=supplier_id]')).to_be_visible()
        form.locator('.pos-item-advanced>summary').click()
        check(not form.locator('.pos-item-advanced').evaluate('e=>e.open'),language+' optional details recoverably disclosed')
        for width in (360, 390, 768, 900, 1280):
            page.set_viewport_size({'width': width, 'height': 900})
            check(form.evaluate('e=>e.scrollWidth<=e.clientWidth+2'), f'{language} {width} whole form no horizontal overflow')
            check(page.locator('.modal:visible .modal-dialog').evaluate('e=>e.getBoundingClientRect().width<=innerWidth+1'),
                  f'{language} {width} dialog fits viewport')
            check(form.locator('#name').evaluate('e=>e.getBoundingClientRect().height>=44'), f'{language} {width} name touch target')
            check(form.locator('#category-options').evaluate('e=>e.getBoundingClientRect().height>=44 && e.getBoundingClientRect().width>=44'),
                  f'{language} {width} category picker touch target')
            check(page.locator('.modal:visible #submit').evaluate('e=>e.getBoundingClientRect().height>=44'),
                  f'{language} {width} submit touch target')
            if width>=768:
                check(form.locator('#cost_price').evaluate('e=>e.getBoundingClientRect().width<=176'), f'{language} {width} compact price')
                check(form.locator('#name').evaluate('e=>e.getBoundingClientRect().width>300'), f'{language} {width} name remains wide')
                check(form.locator('[data-unit-base]').evaluate('e=>e.getBoundingClientRect().width<=240'), f'{language} {width} base unit compact')
                check(form.locator('[data-unit-purchase]').evaluate('e=>e.getBoundingClientRect().width<=240'), f'{language} {width} purchase unit compact')
                check(form.locator('#fx_card_cost').evaluate('e=>e.getBoundingClientRect().width<=176'), f'{language} {width} FX amount compact')
                check(form.locator('#fx_card_currency').evaluate('e=>e.getBoundingClientRect().width<=112'), f'{language} {width} FX currency compact')
            if language.startswith('ar') and width == 900:
                form.locator('[data-unit-new-preset]').scroll_into_view_if_needed()
                screenshot(page, 'POS_ITEM_FORM_900')
            if language.startswith('ar') and width == 390:
                page.locator('.modal:visible .modal-body').evaluate('e=>e.scrollTop=0')
                screenshot(page, 'POS_ITEM_FORM_MOBILE')
            if language.startswith('ar') and width == 1280:
                page.locator('.modal:visible .modal-body').evaluate('e=>e.scrollTop=0')
                screenshot(page, 'POS_ITEM_FORM_DESKTOP')
        form.locator('#name').fill(name)
        form.locator('#cost_price').fill('60')
        form.locator('#unit_price').fill('100')
        form.locator('input.quantity').first.fill('600')
        profile = form.locator('[data-pos-unit-profile]')
        expect(profile.locator('[data-unit-new-preset]')).to_be_visible()
        check(profile.locator('[data-unit-new-preset] option').evaluate_all('nodes=>nodes.map(o=>o.value)')==['custom','carton','box','bag','bundle','pack','dozen'],language+' visible compatible unit choices before any add')
        check(profile.locator('[data-unit-row]').count()==0 and form.locator('[data-unit-payload]').input_value()=='',
              language+' ready choices do not modify unit profile merely by showing')
        profile.locator('[data-unit-new-preset]').select_option('carton')
        check(profile.locator('[data-unit-row]').count()==0 and form.locator('[data-unit-payload]').input_value()=='',
              language+' selecting unit without add does not alter the draft')
        profile.locator('[data-unit-add]').click()
        r = profile.locator('[data-unit-row]').nth(0)
        # Incomplete profile must block submission before any request.
        before = len(posts)
        page.locator('.modal:visible #submit').click()
        expect(profile.locator('[data-unit-error]')).to_be_visible()
        check(len(posts) == before, language+' incomplete package rejected without save')
        expect(r.locator('[data-unit-preset]')).to_have_value('carton')
        r.locator('[data-unit-factor]').fill('30')
        expect(r.locator('[data-unit-label]')).to_have_value(carton+' 30')
        profile.locator('[data-unit-new-preset]').select_option('carton')
        profile.locator('[data-unit-add]').click()
        r2 = profile.locator('[data-unit-row]').nth(1)
        expect(r2.locator('[data-unit-preset]')).to_have_value('carton')
        r2.locator('[data-unit-factor]').fill('24')
        expect(r2.locator('[data-unit-label]')).to_have_value(carton+' 24')
        check(r.locator('[data-unit-factor]').input_value()=='30' and r2.locator('[data-unit-factor]').input_value()=='24',
              language+' carton sizes independent')
        profile.locator('[data-unit-new-preset]').select_option('dozen')
        profile.locator('[data-unit-add]').click()
        rz = profile.locator('[data-unit-row]').nth(2)
        expect(rz.locator('[data-unit-preset]')).to_have_value('dozen')
        expect(rz.locator('[data-unit-label]')).to_have_value(dozen)
        expect(rz.locator('[data-unit-factor]')).to_have_value('12')
        check(rz.locator('[data-unit-factor]').evaluate('e=>e.readOnly'), language+' dozen fixed definition')
        profile.locator('[data-unit-new-preset]').select_option('custom')
        profile.locator('[data-unit-add]').click()
        rc = profile.locator('[data-unit-row]').nth(3)
        rc.locator('[data-unit-label]').fill(custom)
        rc.locator('[data-unit-factor]').fill('7')
        profile.locator('[data-unit-purchase]').select_option('u1')
        expect(form.locator('#receiving_quantity')).to_have_value('30')
        check(form.locator('#receiving_quantity').evaluate('e=>e.readOnly'), language+' selected purchase factor reflected automatically')
        # Allow all asynchronous numeric validation triggered by the rejected
        # click to finish. Correcting the package cannot save the item itself.
        page.wait_for_function("$('#item_form').data('validator').pendingRequest === 0")
        check(len(posts) == before and form.is_visible(), language+' corrected invalid package requires explicit save retry')
        for width in (360, 390, 768, 900, 1280):
            page.set_viewport_size({'width': width, 'height': 900})
            profile.scroll_into_view_if_needed()
            check(profile.evaluate('e=>e.scrollWidth<=e.clientWidth+2'), f'{language} {width} unit picker fits')
            check(r.locator('[data-unit-preset]').evaluate('e=>e.getBoundingClientRect().height>=44'),
                  f'{language} {width} ready-made units touch target')
        if language.startswith('ar'):
            page.set_viewport_size({'width': 390, 'height': 900})
            profile.locator('[data-unit-details]>summary').evaluate("e=>e.scrollIntoView({block:'start'})")
            screenshot(page, 'POS_ITEM_FORM_UNITS')
            page.set_viewport_size({'width': 1280, 'height': 900})
        with page.expect_response(lambda resp:'/items/save/' in resp.url and resp.request.method=='POST') as response:
            page.locator('.modal:visible #submit').click()
        result=response.value.json()
        check(result['success'], language+' packaging saved', result)
        item_id=int(result['id'])
        rows=db(f'SELECT label, factor FROM T_pos_item_unit_options WHERE item_id={item_id} ORDER BY unit_key')
        check(db(f'SELECT category FROM T_items WHERE item_id={item_id}')==[['']], language+' blank category saved')
        check(rows==[[carton+' 30','30.000'],[carton+' 24','24.000'],[dozen,'12.000'],[custom,'7.000']],
              language+' exact named units and factors persisted',rows)
        check(db(f'SELECT SUM(quantity) FROM T_item_quantities WHERE item_id={item_id}')==[['600.000']],language+' one unchanged base stock balance')
        page.goto(base+'/items')
        page.locator(f'a[href*="items/view/{item_id}"]').first.click(force=True)
        form=page.locator('.modal:visible #item_form')
        expect(form.locator('[data-unit-row]').nth(0).locator('[data-unit-label]')).to_have_value(carton+' 30')
        check(form.locator('[data-unit-row]').nth(0).locator('[data-unit-preset]').input_value()=='custom',
              language+' existing historical labels preserved without guessing their type')
        page.locator('.modal:visible .bootstrap-dialog-close-button button').click()
        expect(page.locator('.modal:visible')).to_have_count(0)
        page.locator('.modal-dlg[data-href="items/view"]').click()
        form=page.locator('.modal:visible #item_form')
        expect(form).to_be_visible()
        form.locator('#name').fill(name+' weight')
        form.locator('#cost_price').fill('300')
        form.locator('#unit_price').fill('400')
        form.locator('input.quantity').first.fill('50')
        profile=form.locator('[data-pos-unit-profile]')
        profile.locator('[data-unit-base]').select_option('kg')
        profile.locator('[data-unit-new-preset]').select_option('gram')
        profile.locator('[data-unit-add]').click()
        row=profile.locator('[data-unit-row]').nth(0)
        check(row.locator('[data-unit-preset] option[value=dozen]').count()==0,language+' incompatible piece-only preset excluded')
        expect(row.locator('[data-unit-preset]')).to_have_value('gram')
        expect(row.locator('[data-unit-factor]')).to_have_value('0.001')
        expect(row.locator('[data-unit-label]')).to_have_value(gram)
        check(row.locator('[data-unit-factor]').evaluate('e=>e.readOnly'), language+' gram relation is exact and fixed')
        with page.expect_response(lambda resp:'/items/save/' in resp.url and resp.request.method=='POST') as response:
            page.locator('.modal:visible #submit').click()
        result=response.value.json()
        check(result['success'],language+' measured item saved')
        measured_id=int(result['id'])
        check(db(f'SELECT label,factor FROM T_pos_item_unit_options WHERE item_id={measured_id}')==[[gram,'0.001']],
              language+' exact gram conversion persisted')
        page.goto(base+'/items')
        page.locator('.modal-dlg[data-href="items/view"]').click()
        form=page.locator('.modal:visible #item_form')
        expect(form).to_be_visible()
        form.locator('#name').fill(name+' ordinary')
        form.locator('#cost_price').fill('20')
        form.locator('#unit_price').fill('30')
        profile=form.locator('[data-pos-unit-profile]')
        picker=profile.locator('[data-unit-new-preset]')
        picker.focus()
        picker.press('End')
        expect(picker).to_have_value('dozen')
        check(profile.locator('[data-unit-row]').count()==0 and profile.locator('[data-unit-payload]').input_value()=='',
              language+' keyboard preset selection alone does not add packaging')
        with page.expect_response(lambda resp:'/items/save/' in resp.url and resp.request.method=='POST') as response:
            page.locator('.modal:visible #submit').press('Enter')
        ordinary=response.value.json()
        check(ordinary['success'],language+' ordinary item saved through keyboard')
        ordinary_id=int(ordinary['id'])
        check(db(f'SELECT COUNT(*) FROM T_pos_item_unit_profiles WHERE item_id={ordinary_id}')==[['0']],
              language+' no implicit unit profile from selector or ordinary save')
        check(not errors, language+' no JavaScript errors',errors)
        page.close()
    browser.close()
