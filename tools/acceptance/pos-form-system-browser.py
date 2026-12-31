#!/usr/bin/env python3
"""Scoped screen-form design audit; only fresh synthetic loopback DB.
No live data. Read-only navigation/modal opens except isolated locale setup.
"""
import os
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema = h['base'], h['schema']
db, request, post, fdata, json_ok, check = (h[x] for x in ('db', 'request', 'post', 'fdata', 'json_ok', 'check'))
check(urlsplit(base).hostname == '127.0.0.1' and schema.startswith('pos_forms_') and db('SELECT DATABASE()') == [[schema]], 'isolated local DB')
check(db('SELECT COUNT(*) FROM T_employees') == [['1']], 'fresh DB')
post('login', {'username': 'admin', 'password': 'pointofsale'}, request('login'))
cfg = fdata(request('config'), 'locale_config_form')
cfg.update(language='ar-EG:arabic', number_locale='en_US', currency_code='YER', currency_symbol='ر.ي', currency_decimals='0', quantity_decimals='0', tax_decimals='2', cash_decimals='0', timezone='Asia/Aden')
cfg.pop('date_or_time_format', None)
json_ok(post('config/saveLocale', cfg, request('config')), 'Arabic locale')
routes = [
    'home','items','item_kits','customers','suppliers','employees','expenses','expenses_categories','giftcards','attributes',
    'cash_drawers','cashups','office','reports','sales','receivings','quick_receipts','receivings/stockControl',
    'purchase-fx','fx-retail','supplier-payables','purchase-supplier-reports','opening-balances','customers/receivables',
    'items/negativeStock','inventorycosting','office/payment-methods','office/pricing-settings','office/print-settings',
    'config','config/inventoryPolicy','config/inventoryRules','taxes',
    'reports/summary_sales','reports/detailed_sales','reports/detailed_receivings','reports/detailed_item_sales',
    'reports/specific_customers','reports/specific_employees','reports/specific_suppliers','reports/inventory_summary',
]
modal_paths = {
    'items': ['items/view','items/csvImport'],
    'item_kits': ['item_kits/view'],
    'customers': ['customers/view','customers/csvImport'],
    'suppliers': ['suppliers/view'],
    'employees': ['employees/view'],
    'expenses': ['expenses/view'],
    'expenses_categories': ['expenses_categories/view'],
    'giftcards': ['giftcards/view'],
    'attributes': ['attributes/view'],
    'cashups/history': ['cashups/view'],
}
form_seen = set()
errors = []
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'], args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    pg = browser.new_page(viewport={'width':1280,'height':900})
    pg.route('**/*', lambda r: r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
    pg.on('pageerror', lambda error: errors.append(str(error)))
    pg.set_default_timeout(12000)

    def audit_forms(label, require_forms=False, modal=False):
        # Dynamic modal fragments need at least one mutation microtask.
        pg.wait_for_function("Array.from(document.forms).every(f=>f.matches('.pos-form,.pos-form-fields'))")
        if modal:
            # Bootstrap's opening animation translates the dialog briefly.
            # Wait for the real settled header/footer, not an animation frame.
            pg.wait_for_function("""()=>Array.from(document.querySelectorAll('.modal.in .modal-header,.modal.show .modal-header,.modal.in .modal-footer,.modal.show .modal-footer')).filter(e=>e.getClientRects().length).every(e=>{const r=e.getBoundingClientRect();return r.top>=-1&&r.bottom<=innerHeight+1;})""", timeout=3000)

        result = pg.evaluate("""modal => {
            const scope = modal ? document.querySelector('.modal.in, .modal.show') || document : document;
            const forms = Array.from(scope.querySelectorAll('form'));
            const visible = e => e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
            const overflow = [];
            forms.forEach(f => {
                if (!visible(f) || f.closest('table') || f.dataset.posFormVariant === 'compact') return;
                if (f.clientWidth > 0 && f.scrollWidth > f.clientWidth + 3) overflow.push((f.id || f.action) + ' ' + f.scrollWidth + '/' + f.clientWidth);
            });
            const linked = Array.from(scope.querySelectorAll('input[form], select[form], textarea[form]')).filter(e=>!['hidden','submit','button','reset'].includes(e.type));
            return {forms: forms.length, names: forms.map(f => (f.id || new URL(f.action, location.href).pathname)+':'+(f.dataset.posFormVariant || 'full')),
                    unclassified: forms.filter(f => !f.matches('.pos-form,.pos-form-fields')).length,
                    unlinked: linked.filter(e=>!e.classList.contains('pos-form-linked-control')).length, overflow,
                    pageOverflow: document.documentElement.scrollWidth > innerWidth + 3,
                    modalOverflow: modal && Array.from(document.querySelectorAll('.modal.in .modal-dialog,.modal.show .modal-dialog')).some(d=>d.getBoundingClientRect().width > innerWidth+1),
                    shellOutside: modal && Array.from(document.querySelectorAll('.modal.in .modal-header,.modal.show .modal-header,.modal.in .modal-footer,.modal.show .modal-footer')).filter(visible).some(e=>{const r=e.getBoundingClientRect();return r.top < -1 || r.bottom > innerHeight + 1;}),
                    classicRequired: forms.filter(f=>f.dataset.posFormVariant?.startsWith('classic-')).every(f=>{const note=(f.closest('.modal-body')||f).querySelector('#required_fields_message'); const expected=document.querySelector('meta[name=pos-form-required-message]')?.content;return !note || !expected || note.textContent.trim()===expected;})};
        }""", modal)
        if require_forms: check(result['forms'] > 0, label+' form exists', result)
        check(result['unclassified']==0 and result['unlinked']==0,label+' all form controls adopted', result['names'])
        check(not result['pageOverflow'] and not result['modalOverflow'] and not result['overflow'], label+' no horizontal form overflow', result['overflow'])
        check(result['classicRequired'],label+' required-field note matches design')
        if modal: check(not result['shellOutside'],label+' modal header and footer visible')
        form_seen.update((label.split(' ')[-1], name) for name in result['names'])

    pg.goto(base+'/login')
    for w in (360,390,768,1280):
        pg.set_viewport_size({'width':w,'height':900})
        audit_forms(f'{w} login', True)
    pg.fill('#input-username','admin');pg.fill('[name=password]','pointofsale');pg.click('#submit-button');pg.wait_for_url('**/home')
    check(pg.locator('html').get_attribute('dir') == 'rtl','Arabic browser RTL')
    for path in routes:
        r=pg.goto(base+'/'+path)
        check(r.ok and '/login' not in urlsplit(pg.url).path, 'read-only route '+path, r.status)
        for w in (360,390,768,1280):
            pg.set_viewport_size({'width':w,'height':900})
            audit_forms(f'{w} {path}')
        if path == 'config':
            tabs=pg.locator('a[data-toggle="tab"][href$="_tab"]')
            for i in range(tabs.count()):
                tab=tabs.nth(i)
                if not tab.is_visible(): continue
                tab.click()
                audit_forms('config '+str(tab.get_attribute('href')), True)

    # Open real add/edit modal through its actual page action rather than
    # navigating a fragment on its own; checks dynamic class adoption.
    for page, destinations in modal_paths.items():
        pg.goto(base+'/'+page)
        for destination in destinations:
            selector=f'.modal-dlg[data-href="{destination}"], .modal-dlg[data-href="{destination}/"]'
            button=pg.locator(selector).first
            if not button.is_visible():
                print('SKIP no visible modal action',destination,flush=True)
                continue
            button.click()
            expect(pg.locator('.modal:visible form').first).to_be_visible()
            audit_forms('modal '+destination, True, True)
            for w in (360,390,768,1280):
                pg.set_viewport_size({'width':w,'height':900})
                audit_forms(f'{w} modal {destination}',True,True)
                if w==390 and destination=='suppliers/view' and os.environ.get('POS_FORM_SCREENSHOT'):
                    pg.screenshot(path=os.environ['POS_FORM_SCREENSHOT'])
            cancel = pg.locator('.modal:visible .pos-form-cancel').first
            if destination == 'suppliers/view':
                expect(cancel).to_be_visible()
                before = db('SELECT COUNT(*) FROM T_suppliers')
                pg.fill('#company_name_input','Discarded synthetic supplier draft')
                cancel.click()
                expect(pg.locator('.modal:visible')).to_have_count(0)
                check(db('SELECT COUNT(*) FROM T_suppliers') == before,'Cancel uses existing close path, no supplier created')
            else:
                pg.locator('.modal:visible .bootstrap-dialog-close-button button').first.click()
                expect(pg.locator('.modal:visible')).to_have_count(0)
    # Prove that a legacy form still validates and commits via its real
    # save handler after the common design/cancel action was adopted.
    pg.set_viewport_size({'width':390,'height':900})
    pg.goto(base+'/suppliers')
    pg.locator('.modal-dlg[data-href="suppliers/view"]').first.click()
    form=pg.locator('.modal:visible #supplier_form')
    expect(form).to_be_visible()
    count_before=db('SELECT COUNT(*) FROM T_suppliers')
    save=pg.locator('.modal:visible .bootstrap-dialog-footer-buttons .btn-primary').first
    save.click()
    expect(form).to_be_visible()
    expect(pg.locator('.modal:visible #error_message_box')).not_to_be_empty()
    check(db('SELECT COUNT(*) FROM T_suppliers') == count_before,'invalid supplier draft did not save')
    form.locator('#company_name_input').fill('Synthetic form acceptance supplier')
    form.locator('#first_name').fill('Synthetic')
    form.locator('#last_name').fill('Supplier')
    save.click()
    expect(pg.locator('.modal:visible')).to_have_count(0)
    check(int(db('SELECT COUNT(*) FROM T_suppliers')[0][0]) == int(count_before[0][0])+1,'legacy supplier save actually committed')
    # The design enhancer must never change the submitted payload, disabled
    # fields or values even when dynamic controls live outside their form.
    pg.goto(base+'/home')
    invariant = pg.evaluate("""async () => {
        const host = document.createElement('div');
        host.innerHTML = '<form id="pos-form-payload-test"><input name="name" value="Fixture"><input type="hidden" name="csrf" value="test"><input type="checkbox" name="selected" value="yes" checked><input name="disabled" value="no" disabled><select name="measure"><option value="piece">Piece</option></select></form><input form="pos-form-payload-test" name="qty" value="2">';
        document.body.append(host);
        const form = host.querySelector('form');
        const before = JSON.stringify(Array.from(new FormData(form)));
        await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
        const after = JSON.stringify(Array.from(new FormData(form)));
        const result = {same: before === after, adopted: form.classList.contains('pos-form-fields'), linked: host.querySelector('[form]').classList.contains('pos-form-linked-control')};
        host.remove();
        return result;
    }""")
    check(all(invariant.values()), 'dynamic class adoption leaves payload and form association unchanged', invariant)
    # Check the same design in the supported English left-to-right mode too.
    cfg = fdata(request('config'), 'locale_config_form')
    cfg.update(language='en:english')
    json_ok(post('config/saveLocale', cfg, request('config')), 'English locale')
    pg.goto(base+'/config')
    check(pg.locator('html').get_attribute('dir') != 'rtl','English browser LTR')
    for width in (390,1280):
        pg.set_viewport_size({'width':width,'height':900})
        for path in ('config','sales','receivings','office/pricing-settings','reports/summary_sales'):
            result=pg.goto(base+'/'+path)
            check(result.ok, 'English route '+path,result.status)
            audit_forms(f'{width} English {path}')
    check(not errors,'no JavaScript exceptions',errors)
    print('FORM COVERAGE',len(form_seen), sorted(form_seen),flush=True)
    browser.close()
