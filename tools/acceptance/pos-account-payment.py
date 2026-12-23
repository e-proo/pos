#!/usr/bin/env python3
"""POS-41/42. Run with POS_EXTRA_EXPORT_FORMATS=on on a new disposable pos_*test* database."""
import csv
import json
import os
from html import unescape
from decimal import Decimal
from io import BytesIO, StringIO
from pathlib import Path
from runpy import run_path

from openpyxl import load_workbook
from playwright.sync_api import sync_playwright, expect

if not __debug__:
    raise SystemExit("Assertions required")
f = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, cid, full, mixed, opening, drawer, today = (f[k] for k in ('h', 'cid', 'full', 'mixed', 'opening', 'drawer', 'today'))
scalar, total, forbidden, collect, snapshot = (f[k] for k in ('scalar', 'total', 'forbidden', 'collect', 'checksums'))
path = f'collections/account/{cid}'
statement = f'customers/statementPrint/{cid}?range=all&items=1'
before = snapshot()
form = h.fdata(h.request(path), 'customer-collection-form')
form.update(amount='34000.25', channel='cash')
h.check(forbidden(lambda: h.post(path, form), 409) and snapshot() == before, 'closed shift prevents the entire payment')
f['act']('open', {'drawer_id':drawer, 'opening_cash':'0'})
shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
before = snapshot()
h.check(forbidden(lambda: h.post(path, dict(form,amount='45000.01')), 409) and snapshot() == before, 'no overpayment')
h.check(forbidden(lambda: h.post(path, dict(form,amount='0')), 400) and snapshot() == before, 'no zero payment')
h.check(forbidden(lambda: h.post(path, dict(form,channel='bank')), 400) and snapshot() == before, 'no unconfirmed transfer')
inventory = lambda: h.db('CHECKSUM TABLE T_sales,T_inventory,T_item_quantities,T_sales_items')
stock = inventory()
receipt = h.post(path, form)
root = int(scalar("SELECT receipt_id FROM T_customer_collection_receipts WHERE request_key='" + form['request_key'] + "'"))
rows = h.db(f'SELECT opening_id,sale_id,amount,balance_after FROM T_customer_collection_receipts '
            f'WHERE receipt_id={root} OR parent_receipt_id={root} ORDER BY receipt_id')
h.check(rows == [[str(opening),'NULL','15000.00','0.00'],['NULL',str(full),'15000.00','0.00'],
                 ['NULL',str(mixed),'4000.25','10999.75']], 'FIFO across opening, returned credit sale and mixed invoice', rows)
h.check('45000.00' in receipt and '34000.25' in receipt and '10999.75' in receipt and 'POS42-OPEN' in receipt,
        'one receipt with before, tender, after and breakdown')
h.check(total(shift,'cash') == Decimal('34000.25') and total(shift,'bank') == 0
        and scalar(f"SELECT COUNT(*) FROM T_pos_cash_movements WHERE shift_id={shift} AND kind='collection'") == '1',
        'one cash drawer movement')
after = snapshot()
h.check('34000.25' in h.post(path, form) and snapshot() == after, 'same key replays original receipt')
h.check(forbidden(lambda: h.post(path, dict(form,amount='3000')),409) and snapshot() == after, 'conflicting replay rejected')
h.check(forbidden(lambda: h.post(f'collections/opening/{opening}',dict(form,amount='15000')),409)
        and snapshot() == after, 'account request cannot be reused for a single debt')
balance = json.loads(h.request(f'customers/statement/{cid}?format=json'))
h.check(balance['outstanding'] == '10999.75', 'remaining debt after receipt')
f['verify_directory_balance'](Decimal('10999.75'), display=11000) # Fixture currency uses zero decimals.
report = h.request(f'customers/activity/{cid}?kind=collections&search=POS%20{mixed}')
h.check(f'collections/receipt/{root}' in unescape(report), 'search finds the receipt by a secondary invoice')
data = list(csv.reader(StringIO(h.request(statement+'&format=csv').lstrip('\ufeff'))))
h.check(data[7][1] == '10999.75' and sum('-34000.25' in row for row in data) == 1,
        'itemized CSV has one customer payment and same closing balance')
h.check(sum(row[0] == 'POS42Reconciliation' for row in data) == 3, 'CSV contains both sales and the return')
bank, bank_form = collect(path,'10999.75','bank','FIFO-WALLET')
h.check(total(shift,'bank') == Decimal('10999.75') and total(shift,'cash') == Decimal('34000.25')
        and 'FIFO-WALLET' in bank and inventory() == stock, 'bank settles remainder without sale or inventory change')
h.check(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'] == '0.00', 'customer settled')
f['verify_directory_balance'](0)
h.check('34000.25' in h.request(f'collections/receipt/{root}') and '10999.75' in h.request(f'collections/receipt/{root}'),
        'first account snapshot remains stable')

base = h.base
with sync_playwright() as app:
    browser = app.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'], args=['--no-zygote','--disable-dev-shm-usage'])
    page = browser.new_page()
    page.set_default_timeout(8000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.goto(base+'/login')
    page.fill('#input-username','admin')
    page.fill('[name=password]','pointofsale')
    page.click('#submit-button')
    page.wait_for_url('**/home')
    for width in [390,320,1280]:
        page.set_viewport_size({'width':width,'height':810})
        for url in [f'customers/profile/{cid}', f'collections/account/{cid}', statement, f'collections/receipt/{root}']:
            response = page.goto(base+'/'+url)
            assert response.ok, (url,response.status,page.inner_text('body')[:300])
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1'), (url,width)
            if url == f"collections/receipt/{root}":
                expect(page.locator(".pos-credit-receipt tbody tr")).to_have_count(3)
                assert page.pdf().startswith(b"%PDF-")
            if url == statement:
                expect(page.locator('.pos-nav')).to_be_visible()
                expect(page.locator('.customer-statement .customer-section-nav')).to_be_visible()
                expect(page.locator('.customer-statement .pw-tabs [aria-current=page]')).to_have_attribute('href', base+f'/customers/statementPrint/{cid}')
                expect(page.locator('.statement-items article')).to_have_count(3)
                assert page.locator('tr[data-kind]').first.evaluate('(el) => getComputedStyle(el).display') == ('grid' if width < 768 else 'table-row')
                assert page.locator('#print-statement').bounding_box()['height'] >= 44
                page.emulate_media(media='print')
                expect(page.locator('.pos-nav')).to_be_hidden()
                expect(page.locator('.topbar')).to_be_hidden()
                expect(page.locator('.controls')).to_be_hidden()
                expect(page.locator('#print-statement')).to_be_hidden()
                assert page.locator('tr[data-kind]').first.evaluate('(el) => getComputedStyle(el).display') == 'table-row'
                page.emulate_media(media='screen')
                assert 'POS42Reconciliation' in page.inner_text('.statement-items')
                page.click('#print-statement')
                expect(page.locator('#statement-pdf-dialog')).to_be_visible()
                expect(page.locator('#statement-pdf-dialog [name=scope]')).to_have_count(3)
                page.locator('#statement-pdf-dialog [value=ledger]').check()
                page.click('#statement-pdf-generate')
                expect(page.locator('#statement-pdf-download')).to_be_visible(timeout=20000)
                with page.expect_download() as generated:
                    page.click('#statement-pdf-download')
                assert generated.value.path().read_bytes().startswith(b'%PDF-')
                page.click('#statement-pdf-close')

                with page.expect_download() as download:
                    page.click('a[href*="format=xlsx"]')
                book = load_workbook(BytesIO(download.value.path().read_bytes()),read_only=True)
                rows = list(book.active.values)
                assert sum(row[0] == 'POS42Reconciliation' for row in rows) == 3
                assert page.pdf(prefer_css_page_size=True).startswith(b'%PDF-')
                page.locator('a[href*="tab=summary"]').first.click()
                expect(page.locator('.statement-items')).to_have_count(0)
                assert 'tab=summary' in page.url
            print('PASS',width,url,flush=True)
    browser.close()
