#!/usr/bin/env python3
"""Employee permission UX acceptance against a fresh, disposable local database."""
import os
from pathlib import Path
from runpy import run_path
from playwright.sync_api import expect, sync_playwright

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
db, request, post, check, json_ok, fdata = (h[k] for k in ('db', 'request', 'post', 'check', 'json_ok', 'fdata'))
base, schema = h['base'], h['schema']
check(schema.startswith('pos_permissions_') and h['urlsplit'](base).hostname == '127.0.0.1'
      and db('SELECT DATABASE()') == [[schema]], 'isolated local test')
check(db('SELECT COUNT(*) FROM T_employees') == [['1']], 'fresh employees')
post('login', {'username': 'admin', 'password': 'pointofsale'}, request('login'))
page = request('config')
locale_fields = fdata(page, 'locale_config_form')
locale_fields.update(language='ar-EG:arabic', number_locale='en_US', currency_code='YER',
                     currency_symbol='ر.ي', currency_decimals='0', quantity_decimals='0',
                     tax_decimals='2', cash_decimals='0', timezone='Asia/Aden')
locale_fields.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', locale_fields, page), 'Arabic locale')
location_grant = db("SELECT permission_id FROM T_permissions WHERE module_id='sales' AND location_id IS NOT NULL ORDER BY permission_id")[0][0]
fixtures = {'home': 'home', 'sales': 'both', location_grant: '--', 'reports_sales': 'office'}
def create(username, grants):
    page = request('employees/view')
    fields = fdata(page, 'employee_form')
    fields.update(first_name='Test', last_name='Employee', email='', username=username,
                  language='ar-EG:arabic', password='test-only-12345', repeat_password='test-only-12345')
    for grant, menu in grants.items():
        fields['grant_' + grant] = grant
        fields['menu_group_' + grant] = menu
    return int(json_ok(post('employees/save', fields, page), 'create test employee')['id'])
def current(employee):
    return dict(db(f'SELECT permission_id, menu_group FROM T_grants WHERE person_id={employee}'))
employee = create('perm_cashier', fixtures)
delegate = create('perm_delegate', {'home': 'home', 'employees': 'home', 'sales': 'home', location_grant: '--'})
low = create('perm_low', {'home': 'home', 'sales': 'home'})
check(current(employee) == fixtures, 'fixture grants including orphan detail and exact menu group')

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                 args=['--no-sandbox', '--no-zygote', '--disable-dev-shm-usage', '--disable-background-networking'])
    pg = browser.new_page(viewport={'width': 1280, 'height': 900})
    errors = []
    pg.on('pageerror', lambda error: errors.append(str(error)))
    pg.route('**/*', lambda r: r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
    pg.set_default_timeout(15000)
    def login(user, password):
        pg.goto(base + '/login')
        pg.fill('#input-username', user)
        pg.fill('[name=password]', password)
        pg.click('#submit-button')
        pg.wait_for_url('**/home')
        pg.goto(base + '/employees')
    def edit(employee_id):
        pg.goto(base + '/employees')
        link = pg.locator(f'a[href*="employees/view/{employee_id}"]').first
        expect(link).to_be_visible()
        link.scroll_into_view_if_needed()
        link.click()
        pg.locator('.modal:visible #employee_form a[href="#employee_permission_info"]').click()
        panel = pg.locator('.modal:visible .employee-permissions')
        expect(panel).to_be_visible()
        expect(panel.locator('[data-ep-total]')).not_to_have_text('0')
        return panel
    def close():
        pg.locator('.modal:visible .bootstrap-dialog-close-button button').click()
        expect(pg.locator('.modal:visible')).to_have_count(0)
    def grants_in_form():
        return pg.locator('#employee_form').evaluate("""form => {
            const data=new FormData(form), grants={};
            for (const [key,value] of data.entries()) {
                if (key.startsWith('grant_')) grants[value]=data.get('menu_group_'+value) ?? '--';
            }
            return grants;
        }""")
    def reveal(item):
        group = item.locator('xpath=ancestor::details[@data-ep-group]')
        if group.get_attribute('open') is None:
            group.locator(':scope > summary').click()
    login('admin', 'pointofsale')
    # Evaluate the complete add/edit modal, not only the permissions component.
    pg.locator('button[data-href="employees/view"]').click()
    modal = pg.locator('.modal:visible')
    form = modal.locator('#employee_form')
    expect(form).to_be_visible()
    form.locator('#first_name').fill('موظف')
    form.locator('#last_name').fill('تجريبي')
    for width in (1280, 768, 390, 360):
        pg.set_viewport_size({'width': width, 'height': 740})
        check(form.locator('.pos-form-tabs').evaluate('el => new Set([...el.querySelectorAll("li")].map(i=>i.getBoundingClientRect().top)).size === 1'),
              f'{width}px all three tabs on one row')
        for pane_id, field in (('employee_basic_info', '#first_name'),
                               ('employee_login_info', '#username'),
                               ('employee_permission_info', '[data-ep-search]')):
            form.locator(f'a[href="#{pane_id}"]').click()
            pane = form.locator('#' + pane_id)
            expect(pane).to_be_visible()
            check(pane.evaluate('el => el.scrollWidth <= el.clientWidth + 2'),
                  f'{width}px {pane_id} no horizontal overflow')
            check(pane.locator(field).bounding_box()['height'] >= 44,
                  f'{width}px {pane_id} touch-sized fields')
            check(modal.locator('#submit').evaluate('el => el.getBoundingClientRect().bottom <= innerHeight'),
                  f'{width}px {pane_id} save remains visible')
            if width == 1280 and pane_id == 'employee_basic_info' and os.getenv('POS_EMPLOYEE_DESKTOP_SCREENSHOT'):
                modal.locator('.modal-body').evaluate('el => el.scrollTop = 0')
                pg.evaluate('document.activeElement.blur()')
                pg.screenshot(path=os.environ['POS_EMPLOYEE_DESKTOP_SCREENSHOT'])
    pg.set_viewport_size({'width': 390, 'height': 900})
    form.locator('a[href="#employee_basic_info"]').click()
    check(form.locator('#first_name').get_attribute('aria-required') == 'true', 'required name has accessible required state')
    check(form.locator('[for=first_name]').evaluate('el => getComputedStyle(el, "::after").content') == '"*"', 'required label has explicit marker')
    form.locator('#first_name').fill('موظف')
    form.locator('#last_name').fill('تجريبي')
    if os.getenv('POS_EMPLOYEE_PERSONAL_SCREENSHOT'):
        pg.evaluate('document.activeElement.blur()')
        pg.screenshot(path=os.environ['POS_EMPLOYEE_PERSONAL_SCREENSHOT'])
    form.locator('#employee-basic-tab').focus()
    pg.keyboard.press('ArrowLeft')
    expect(form.locator('#employee_login_info')).to_be_visible()
    expect(form.locator('#employee-login-tab')).to_have_attribute('aria-selected', 'true')
    expect(form.locator('#employee-login-tab')).to_be_focused()
    check(True, 'RTL keyboard tab navigation')
    form.locator('#username').fill('sample_new_employee')
    if os.getenv('POS_EMPLOYEE_ACCOUNT_SCREENSHOT'):
        pg.evaluate('document.activeElement.blur()')
        pg.screenshot(path=os.environ['POS_EMPLOYEE_ACCOUNT_SCREENSHOT'])
    form.locator('#password').fill('test-only-12345')
    form.locator('#repeat_password').fill('test-only-12345')
    form.locator('a[href="#employee_permission_info"]').click()
    new_panel = form.locator('.employee-permissions')
    homepage = new_panel.locator('input[type=checkbox][name=grant_home]')
    reveal(homepage)
    homepage.check()
    modal.locator('#submit').click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    check(db("SELECT COUNT(*) FROM T_employees WHERE username='sample_new_employee'") == [['1']],
          'full add form saves through existing employee endpoint')
    panel = edit(employee)
    form = pg.locator('.modal:visible #employee_form')
    form.locator('a[href="#employee_basic_info"]').click()
    expect(form.locator('#first_name')).to_have_value('Test')
    form.locator('.pos-form-disclosure > summary').click()
    expect(form.locator('#address_1')).to_be_visible()
    form.locator('#first_name').fill('Discard me')
    pg.locator('.modal:visible #employee-cancel').click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    panel = edit(employee)
    form = pg.locator('.modal:visible #employee_form')
    form.locator('a[href="#employee_basic_info"]').click()
    expect(form.locator('#first_name')).to_have_value('Test')
    check(current(employee) == fixtures, 'explicit Cancel preserves prior employee and grants')
    form.locator('a[href="#employee_permission_info"]').click()
    check(panel.evaluate('el => getComputedStyle(el).direction') == 'rtl', 'Arabic RTL')
    check(grants_in_form() == fixtures, 'actual form exactly preserves grants and menu groups')
    expect(panel.locator('[data-ep-total]')).to_have_text(str(len(fixtures)))
    group_count = panel.locator('[data-ep-group]').count()
    check(group_count >= 4, 'work areas grouped', group_count)
    for width in (1280, 768, 390, 360):
        pg.set_viewport_size({'width': width, 'height': 900})
        panel.scroll_into_view_if_needed()
        check(panel.evaluate('el => el.scrollWidth <= el.clientWidth + 2'), f'{width}px no horizontal overflow')
        check(panel.locator('.ep-group-summary').first.bounding_box()['height'] >= 44, f'{width}px touch target')
    pg.set_viewport_size({'width': 390, 'height': 900})
    if os.getenv('POS_PERMISSIONS_SCREENSHOT'):
        pg.locator('.modal:visible .modal-body').evaluate('el => el.scrollTop = 0')
        pg.evaluate('document.activeElement.blur()')
        pg.screenshot(path=os.environ['POS_PERMISSIONS_SCREENSHOT'])
    panel.locator('[data-ep-search]').fill('تغيير سعر البيع')
    card = panel.locator('[data-ep-card]').filter(has=pg.locator('input[type=checkbox][name=grant_sales]'))
    expect(card).to_be_visible()
    price = card.locator('[name=grant_sales_change_price]')
    expect(price).to_be_visible()
    expect(price).not_to_be_checked()
    if os.getenv('POS_PERMISSIONS_DETAIL_SCREENSHOT'):
        price.scroll_into_view_if_needed()
        pg.screenshot(path=os.environ['POS_PERMISSIONS_DETAIL_SCREENSHOT'])
    check(card.evaluate('el => el.scrollWidth <= el.clientWidth + 2'), 'mobile expanded details fit')
    check(grants_in_form() == fixtures, 'search does not change selection')
    panel.locator('[data-ep-search]').fill('does-not-exist-12345')
    expect(panel.locator('[data-ep-empty]')).to_be_visible()
    panel.locator('[data-ep-search]').fill('')
    panel.locator('[data-ep-selected-only]').check()
    check(grants_in_form() == fixtures, 'selected-only filter preserves grant submission')
    panel.locator('[data-ep-selected-only]').uncheck()
    sales = panel.locator('input[type=checkbox][name=grant_sales]')
    reveal(sales)
    sales.uncheck()
    check(location_grant not in grants_in_form() and 'sales' not in grants_in_form(), 'explicit section off removes draft grants')
    sales.check()
    check(grants_in_form() == fixtures, 'toggle on restores previous draft; no automatic new access')
    expect(price).not_to_be_checked()
    pg.locator('.modal:visible #submit').click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    check(current(employee) == fixtures, 'save without changes retains exact grants')
    panel = edit(employee)
    panel.locator('[data-ep-search]').fill('تغيير سعر البيع')
    panel.locator('input[type=checkbox][name=grant_sales_change_price]').check()
    pg.locator('#employee_form a[href="#employee_login_info"]').click()
    pg.locator('#employee_form [name=password]').fill('x' * 73)
    pg.locator('#employee_form [name=repeat_password]').fill('x' * 73)
    pg.locator('.modal:visible #submit').click()
    expect(pg.locator('#employee-save-error')).to_be_visible()
    expect(pg.locator('#submit')).to_be_enabled()
    check(current(employee) == fixtures, 'server validation failure has no grant writes')
    check(grants_in_form() == fixtures | {'sales_change_price': '--'}, 'server failure retains permission draft')
    pg.locator('#employee_form [name=password]').fill('')
    pg.locator('#employee_form [name=repeat_password]').fill('')
    pg.locator('.modal:visible #submit').click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    check(current(employee) == fixtures | {'sales_change_price': '--'}, 'one confirmed new access only')
    panel = edit(1)
    for name in ('employees', 'home', 'office'):
        expect(panel.locator(f'input[type=checkbox][name=grant_{name}]')).to_be_disabled()
        check(name in grants_in_form(), f'owner minimum grant {name} preserved')
    close()
    pg.context.clear_cookies()
    login('perm_delegate', 'test-only-12345')
    panel = edit(low)
    expect(panel.locator('input[type=checkbox][name=grant_config]')).to_be_disabled()
    check('config' not in grants_in_form(), 'unassignable permission not submitted')
    expect(panel.locator('input[type=checkbox][name=grant_sales]')).to_be_checked()
    check(grants_in_form() == current(low), 'delegate form keeps only target scopes')
    for name in ('home', 'sales'):
        item = panel.locator(f'input[type=checkbox][name=grant_{name}]')
        reveal(item)
        item.uncheck()
    pg.locator('.modal:visible #submit').click()
    expect(panel.locator('[data-ep-error]')).to_be_visible()
    check(current(low) == {'home': 'home', 'sales': 'home'}, 'no false success on empty grant draft')
    close()
    check(not errors, 'no JavaScript exceptions', errors)
    browser.close()
