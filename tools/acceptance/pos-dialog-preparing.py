#!/usr/bin/env python3
"""Delayed AJAX write dialog acceptance, disposable loopback DB only."""
import os
import re
from pathlib import Path
from runpy import run_path
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, check, base, schema = (h[k] for k in ('db', 'check', 'base', 'schema'))
check(schema.startswith('pos_') and h['urlsplit'](base).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[schema]], 'isolated dialog acceptance DB')
prefix = uuid4().hex[:8]
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
        args=['--no-sandbox', '--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    page = browser.new_page(viewport={'width': 1280, 'height': 900})
    page.set_default_timeout(15000)
    posts, errors = [], []
    page.on('request', lambda req: posts.append(req.url) if req.method == 'POST' and '/save' in req.url else None)
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
    page.goto(base+'/login')
    page.fill('#input-username', 'admin')
    page.fill('[name=password]', 'pointofsale')
    page.click('#submit-button')
    page.wait_for_url('**/home')
    if os.getenv('POS_DIALOG_LEGACY_ONLY') == '1':
        page.goto(base+'/employees')
        check(not page.locator('body').evaluate("e=>e.classList.contains('pos-modern')"),'actual old theme enabled')
        held=[]
        page.route('**/employees/view', lambda route: held.append(route))
        page.locator('button[data-href="employees/view"]').click()
        modal=page.locator('.bootstrap-dialog:visible')
        expect(modal).to_be_visible()
        check(modal.locator('.pos-dialog-stage').count()==0,'old theme retains original dialog path')
        page.wait_for_timeout(200)
        held[0].continue_()
        expect(modal.locator('#employee_form')).to_be_visible()
        modal.locator('.bootstrap-dialog-close-button button').click()
        expect(modal).to_have_count(0)
        check(not posts and not errors,'old theme dialog closes without write or JS error')
        browser.close()
        raise SystemExit(0)

    def open_delayed(module, width):
        page.set_viewport_size({'width': width, 'height': 900})
        page.goto(base+'/'+module)
        matcher = '**/'+module+'/view'
        held = []
        handler = lambda route: held.append(route)
        page.route(matcher, handler)
        before = len(posts)
        page.locator(f'button[data-href="{module}/view"]').click()
        modal = page.locator('.bootstrap-dialog:visible')
        expect(modal).to_have_class(re.compile(r'\bpos-dialog-preparing\b'))
        expect(modal.locator('.pos-dialog-status')).to_be_visible()
        expect(modal.locator('.pos-dialog-status')).to_contain_text(page.locator('meta[name="pos-dialog-loading"]').get_attribute('content'))
        expect(modal.locator('.bootstrap-dialog-close-button button')).to_be_visible()
        expect(modal.locator('#pos-dialog-wait-cancel')).to_be_enabled()
        expect(modal.locator('#submit')).to_be_disabled()
        if module=='items':
            expect(modal.locator('#new')).to_be_disabled()
        check(modal.locator('form').count()==0, f'{module} {width} no pre-response form')
        page.wait_for_timeout(240)
        check(len(held)==1, f'{module} {width} held exact GET')
        header = modal.locator('.modal-header').evaluate('e=>getComputedStyle(e).backgroundColor')
        radius = modal.locator('.modal-content').evaluate('e=>getComputedStyle(e).borderRadius')
        shell_width = modal.locator('.modal-dialog').bounding_box()['width']
        check(radius=='16px' and modal.locator('.modal-header').bounding_box()['height']>=44, f'{module} {width} modern shell first frame')
        if module=='items' and width==390 and os.getenv('POS_DIALOG_LOADING_SCREENSHOT'):
            page.screenshot(path=os.environ['POS_DIALOG_LOADING_SCREENSHOT'], animations='disabled')
        check(modal.locator('.modal-dialog').evaluate('e=>e.scrollWidth<=e.clientWidth+2 && e.getBoundingClientRect().width<=innerWidth'), f'{module} {width} loading fits')
        # The loading Enter keyboard interaction must never trigger a write;
        # keep key down across the response to catch the former global hotkey.
        modal.evaluate('e=>e.focus()')
        page.keyboard.down('Enter')
        page.wait_for_timeout(120)
        check(len(posts)==before, f'{module} {width} loader blocks submit')
        return modal, held, matcher, handler, (header, radius, shell_width), before

    def ready(module, width, modal, held, matcher, handler, style, before):
        held[0].continue_()
        form = modal.locator('#item_form' if module=='items' else '#employee_form')
        expect(form).to_be_visible()
        expect(modal).not_to_have_class(re.compile(r'\bpos-dialog-preparing\b'))
        page.keyboard.up('Enter')
        expect(modal.locator('#submit')).to_be_enabled()
        check(len(posts)==before, f'{module} {width} held Enter released without POST')
        check(form.evaluate('f=>f.matches(".pos-form,.pos-form-fields") && !f.closest("[inert]")'), f'{module} {width} prepared before reveal')
        if module=='items':
            check(form.locator('#cost_price').evaluate('e=>!!e.closest(".pos-field-compact")'), f'{module} {width} semantic cost field width prepared')
        check(modal.locator('.modal-header').evaluate('e=>getComputedStyle(e).backgroundColor')==style[0]
              and modal.locator('.modal-content').evaluate('e=>getComputedStyle(e).borderRadius')==style[1]
              and abs(modal.locator('.modal-dialog').bounding_box()['width']-style[2])<2,
              f'{module} {width} stable shell')
        check(form.evaluate('e=>e.scrollWidth<=e.clientWidth+3'), f'{module} {width} prepared form fits')
        if module=='items' and width==390 and os.getenv('POS_DIALOG_READY_SCREENSHOT'):
            page.screenshot(path=os.environ['POS_DIALOG_READY_SCREENSHOT'], animations='disabled')
        page.unroute(matcher, handler)
        return form

    for module in ('items','employees'):
        for width in (390,1280):
            state=open_delayed(module,width)
            modal = state[0]
            form=ready(module,width,*state)
            if width==390:
                modal.locator('.bootstrap-dialog-close-button button').click()
                expect(modal).to_have_count(0)
                check(len(posts)==state[-1], f'{module} closing mobile draft writes nothing')
                continue
            if module=='items':
                name='Preparing QA item '+prefix
                form.locator('#name').fill(name)
                form.locator('#cost_price').fill('10')
                form.locator('#unit_price').fill('20')
                modal.locator('#submit').click()
                expect(modal).to_have_count(0)
                check(db(f"SELECT COUNT(*) FROM T_items WHERE name='{name}'")==[['1']], 'prepared item saves once')
            else:
                username='preparing_'+prefix
                form.locator('#first_name').fill('Preparing')
                form.locator('#last_name').fill('QA')
                form.locator('#employee-login-tab').click()
                form.locator('#username').fill(username)
                form.locator('#password').fill('test-only-12345')
                form.locator('#repeat_password').fill('test-only-12345')
                form.locator('#employee-permissions-tab').click()
                homepage=form.locator('input[name=grant_home]')
                group=homepage.locator('xpath=ancestor::details[@data-ep-group]')
                if group.get_attribute('open') is None:
                    group.locator(':scope > summary').click()
                homepage.check()
                modal.locator('#submit').click()
                expect(modal).to_have_count(0)
                check(db(f"SELECT COUNT(*) FROM T_employees WHERE username='{username}'")==[['1']], 'prepared employee saves once')
                check(db(f"SELECT g.permission_id FROM T_grants g JOIN T_employees e USING(person_id) WHERE username='{username}'")==[['home']], 'prepared employee grants only chosen home access')
            check(len(posts)==state[-1]+1,f'{module} one save request')

    # No legacy flash on HTTP failure; retry only reissues GET, while cancel
    # aborts a pending read without any save.
    modal, held, matcher, handler, style, before=open_delayed('items',390)
    page.keyboard.up('Enter')
    held[0].fulfill(status=503, body='unavailable', content_type='text/plain')
    expect(modal.locator('.pos-dialog-status')).to_have_attribute('role','alert')
    expect(modal.locator('.pos-dialog-retry')).to_be_visible()
    expect(modal.locator('#submit')).to_be_disabled()
    modal.locator('.pos-dialog-retry').click()
    expect(modal.locator('.pos-dialog-status')).to_have_attribute('role','status')
    page.wait_for_timeout(200)
    check(len(held)==2, 'retry only another GET')
    held[1].continue_()
    expect(modal.locator('#item_form')).to_be_visible()
    expect(modal).not_to_have_class(re.compile(r'\bpos-dialog-preparing\b'))
    modal.locator('.bootstrap-dialog-close-button button').click()
    expect(modal).to_have_count(0)
    page.unroute(matcher,handler)
    check(len(posts)==before, 'retry and close do not save')
    modal,held,matcher,handler,style,before=open_delayed('employees',390)
    page.keyboard.up('Enter')
    held[0].fulfill(status=200, body='<!doctype html><html><body><form id="login-form"></form></body></html>', content_type='text/html')
    expect(modal.locator('.pos-dialog-status')).to_have_attribute('role','alert')
    check(modal.locator('#login-form').count()==0,'redirected login document never appears in write dialog')
    expect(modal.locator('#submit')).to_be_disabled()
    modal.locator('#pos-dialog-wait-cancel').click()
    expect(modal).to_have_count(0)
    page.unroute(matcher,handler)
    check(len(posts)==before,'redirected login response cannot save')
    modal,held,matcher,handler,style,before=open_delayed('employees',1280)
    page.keyboard.up('Enter')
    modal.locator('#pos-dialog-wait-cancel').click()
    expect(modal).to_have_count(0)
    try:
        held[0].abort()
    except Exception:
        pass  # browser already cancelled this intercepted GET
    page.unroute(matcher,handler)
    check(len(posts)==before,'cancel while loading does not save')

    # A read-only dialog retains its original presentation while the AJAX
    # write dialogs use the preparing shell.
    page.goto(base+'/sales')
    read_only=[]
    page.route('**/sales/salesKeyboardHelp',lambda route:read_only.append(route))
    page.locator('#show_keyboard_help').click()
    modal=page.locator('.bootstrap-dialog:visible')
    expect(modal).to_be_visible()
    page.wait_for_timeout(200)
    check(len(read_only)==1 and modal.locator('.pos-dialog-stage').count()==0,
          'read-only keyboard help retains original path')
    read_only[0].continue_()
    expect(modal.locator('.bootstrap-dialog-message')).not_to_be_empty()
    modal.locator('.bootstrap-dialog-close-button button').click()
    expect(modal).to_have_count(0)

    # The same common write path serves other classic and custom forms.
    # Check these real launchers so preparation does not hide a valid fragment.
    other_dialogs = {
        'items': ('items/csvImport',), 'customers': ('customers/view','customers/csvImport'),
        'suppliers': ('suppliers/view',), 'item_kits': ('item_kits/view',),
        'expenses': ('expenses/view',), 'expenses_categories': ('expenses_categories/view',),
        'giftcards': ('giftcards/view',), 'attributes': ('attributes/view',),
    }
    for module, destinations in other_dialogs.items():
        page.goto(base+'/'+module)
        for destination in destinations:
            page.set_viewport_size({'width':390,'height':900})
            launcher=page.locator(f'.modal-dlg[data-href="{destination}"]').first
            disclosure=launcher.locator('xpath=ancestor::details[not(@open)]').first
            if disclosure.count():
                disclosure.locator(':scope > summary').click()
            expect(launcher).to_be_visible()
            launcher.click()
            modal=page.locator('.bootstrap-dialog:visible')
            expect(modal.locator('form').first).to_be_visible()
            expect(modal).to_have_class(re.compile(r'\bpos-dialog-managed\b'))
            expect(modal).not_to_have_class(re.compile(r'\bpos-dialog-preparing\b'))
            check(modal.locator('form').first.evaluate('f=>f.matches(".pos-form,.pos-form-fields")'),f'{destination} prepared form')
            for width in (390,1280):
                page.set_viewport_size({'width':width,'height':900})
                check(modal.locator('.modal-dialog').evaluate('e=>e.getBoundingClientRect().width<=innerWidth+1'), f'{destination} {width} shell fits')
            modal.locator('.bootstrap-dialog-close-button button').click()
            expect(modal).to_have_count(0)

    # The just-created user has only home access, not the right to open or
    # alter employee or stock forms.
    restricted=browser.new_page(viewport={'width':390,'height':900})
    restricted.route('**/*', lambda route: route.continue_() if route.request.url.startswith((base+'/', 'blob:', 'data:')) else route.abort())
    restricted.goto(base+'/login')
    restricted.fill('#input-username',username)
    restricted.fill('[name=password]','test-only-12345')
    restricted.click('#submit-button')
    restricted.wait_for_url('**/home')
    for path,formid in (('employees/view','#employee_form'),('items/view','#item_form')):
        restricted.goto(base+'/'+path)
        check('/no_access/' in restricted.url and restricted.locator(formid).count()==0,
              'new restricted user cannot access '+path)
    check(not errors, 'no browser script errors', errors)
    browser.close()
