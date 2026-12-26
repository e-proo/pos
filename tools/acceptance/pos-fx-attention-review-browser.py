"""Verify exact invoice-review workflow on isolated synthetic seeded POS only."""
import os
import subprocess
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import sync_playwright, expect

base = os.environ['POS_URL'].rstrip('/')
assert urlsplit(base).hostname == '127.0.0.1'
assert os.environ['POS_ACCEPTANCE_DATABASE'] == 'ospos_demo'

def sql(query):
    return subprocess.check_output([os.environ['POS_DB_CLI'], '-N', '-B', '-e', query], text=True).strip()

assert sql('SELECT DATABASE()') == 'ospos_demo'
item, line, location = map(int, sql("""SELECT l.item_id,l.line_id,l.location_id
    FROM ospos_purchase_currency_invoice_lines l JOIN ospos_purchase_currency_invoices h ON h.invoice_id=l.invoice_id
    WHERE h.invoice_reference='DEMO-SAR-100' LIMIT 1""").split('\t'))

def queue():
    # Reproduce an allowed pending review against the seeded posted invoice;
    # no fixture mutation is made to a real store.
    sql(f"""INSERT INTO ospos_fx_retail_attention(item_id,line_id,reason)
        VALUES({item},{line},'tracking_source') ON DUPLICATE KEY UPDATE line_id=VALUES(line_id),reason=VALUES(reason)""")

def state():
    return sql(f"""SELECT i.unit_price,i.cost_price,s.source_cost,s.source_invoice_line_id,s.revision
        FROM ospos_items i JOIN ospos_fx_retail_sources s ON s.item_id=i.item_id WHERE i.item_id={item}""")

def pending():
    return sql(f"SELECT COUNT(*) FROM ospos_fx_retail_attention WHERE item_id={item}")

queue()
original = state()
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
        args=['--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    for width in (390, 1280):
        ctx = browser.new_context(viewport={'width':width,'height':900},has_touch=width==390,is_mobile=width==390)
        page = ctx.new_page()
        errors = []
        page.on('pageerror', lambda e: errors.append(str(e)))
        ctx.route('**/*', lambda r:r.continue_() if urlsplit(r.request.url).netloc==urlsplit(base).netloc else r.abort())
        page.goto(base+'/login')
        page.locator('#input-username').fill(os.environ['POS_TEST_USERNAME'])
        page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
        page.locator('#submit-button').click()
        page.wait_for_url(lambda u:urlsplit(u).path=='/home')
        page.goto(base+'/receivings')
        pricing = page.locator('.recv-section-nav [data-receiving-section=pricing]')
        if not pricing.is_visible():
            page.locator('.recv-section-nav .pw-switch').click()
        pricing.click()
        page.locator('[data-fx-tab=attention]').click()
        action = page.locator(f'#fx-attention-review-{item}')
        expect(action).to_be_visible()
        href = action.get_attribute('href')
        assert urlsplit(href).path.endswith('/fx-retail')
        params = parse_qs(urlsplit(href).query)
        assert params['tab']==['attention'] and params['item']==[str(item)] and params['line']==[str(line)]
        with page.expect_navigation() as navigation:
            action.click()
        assert navigation.value.status == 200
        dialog = page.locator('#fx-cost-source')
        expect(dialog).to_be_visible()
        assert dialog.evaluate("el => el.matches(':modal')")
        expect(dialog.locator('.recv-fx-review-summary')).to_contain_text('DEMO-SAR-100')
        expect(dialog.locator('.recv-fx-review-summary')).to_contain_text('0.4 SAR')
        expect(dialog.locator('.recv-fx-review-summary')).to_contain_text('حليب مستورد')
        expect(dialog.locator('#fx-source-title')).to_contain_text('مراجعة الفاتورة')
        assert dialog.locator('#fx-q').count() == 0
        assert dialog.locator('input[name=item_id]').input_value() == str(item)
        assert dialog.locator('input[name=invoice_line_id]').input_value() == str(line)
        assert dialog.locator('#fx-margin').input_value().startswith('50')
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        assert dialog.evaluate("e=>e.scrollWidth<=e.clientWidth+2")
        assert state()==original and pending()=='1'
        dialog.locator('.recv-cost-close button').click()
        expect(dialog).to_be_hidden()
        expect(action).to_be_focused()
        assert state()==original and pending()=='1'
        # Ordinary add-source remains accessible after closing a focused review.
        page.locator('#fx-add-source').click()
        expect(dialog.locator('#fx-q')).to_be_visible()
        dialog.locator('.recv-cost-close button').click()
        expect(dialog).to_be_hidden()
        # The original receipt deep link also remains compatible (integer hidden inputs).
        r=page.goto(base+f'/fx-retail?item={item}&line={line}#fx-cost-source')
        assert r.status==200
        expect(dialog.locator('#fx-invoice-line')).to_have_value(str(line))
        expect(dialog).to_be_visible()
        dialog.locator('.recv-cost-close button').click()
        expect(dialog).to_be_hidden()
        # Mismatched item/line and now inaccessible exact location do not disclose data.
        r=page.goto(base+f'/fx-retail?tab=attention&item={item}&line={line+987654}#fx-cost-source')
        assert r.status==200
        expect(dialog).to_be_hidden()
        expect(page.locator('.alert-danger')).to_contain_text('تغيّر سجل المراجعة')
        grants=sql(f"""SELECT g.permission_id,g.menu_group FROM ospos_grants g JOIN ospos_permissions p ON p.permission_id=g.permission_id
            WHERE g.person_id=1 AND p.location_id={location} AND p.module_id='receivings'""").splitlines()
        assert grants
        sql(f"""DELETE g FROM ospos_grants g JOIN ospos_permissions p ON p.permission_id=g.permission_id
            WHERE g.person_id=1 AND p.location_id={location} AND p.module_id='receivings'""")
        try:
            r=page.goto(href)
            assert r.status==200
            expect(dialog).to_be_hidden()
            expect(page.locator('.alert-danger')).to_contain_text('تغيّر سجل المراجعة')
            assert 'DEMO-SAR-100' not in page.locator('#fx-attention').inner_text()
        finally:
            for grant in grants:
                permission,group=grant.split('\t')
                sql("INSERT INTO ospos_grants(person_id,permission_id,menu_group) VALUES(1,'"+permission+"','"+group+"')")
        assert not errors, errors
        print(f'PASS {width}: actual row click 200, focused invoice summary, close/ordinary add, existing receipt link, invalid and unauthorized warehouse, no data mutation',flush=True)
        ctx.close()
    # An exact review that disappeared while the modal was open must not be applied.
    ctx=browser.new_context(viewport={'width':1280,'height':900})
    page=ctx.new_page()
    page.goto(base+'/login')
    page.locator('#input-username').fill(os.environ['POS_TEST_USERNAME'])
    page.locator('input[name=password]').fill(os.environ['POS_TEST_PASSWORD'])
    page.locator('#submit-button').click()
    page.wait_for_url(lambda u:urlsplit(u).path=='/home')
    page.goto(base+f'/fx-retail?tab=attention&item={item}&line={line}')
    dlg=page.locator('#fx-cost-source')
    expect(dlg).to_be_visible()
    sql(f'DELETE FROM ospos_fx_retail_attention WHERE item_id={item}')
    with page.expect_navigation() as navigation:
        dlg.locator('button[name=preview_after_source]').click()
    assert navigation.value.status==409
    expect(dlg).to_be_hidden()
    expect(page.locator('.alert-danger')).to_contain_text('تغيّر سجل المراجعة')
    assert state()==original and pending()=='0'
    print('PASS stale pending review rejected 409 without changing source or price',flush=True)
    queue()
    page.goto(base+f'/fx-retail?tab=attention&item={item}&line={line}')
    expect(dlg).to_be_visible()
    dlg.locator('#fx-margin').fill('70')
    with page.expect_navigation() as navigation:
        dlg.locator('button[name=preview_after_source]').click()
    assert navigation.value.status==200
    expect(page.locator('#fx-review-table')).to_be_visible()
    assert pending()=='0'
    updated=state().split('\t')
    prior=original.split('\t')
    assert updated[:4]==prior[:4] and int(updated[4])==int(prior[4])+1
    assert sql(f'SELECT margin_target FROM ospos_fx_retail_sources WHERE item_id={item}')=='70.00000000'
    print('PASS explicit source save shows price proposal, source revision changes, sale and catalog cost remain unchanged',flush=True)
    ctx.close()
    browser.close()
