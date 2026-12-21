#!/usr/bin/env python3
"""Checks the debtor list and cash collection on a disposable phase 2 fixture."""
import csv
import os
import re
from decimal import Decimal
from io import BytesIO, StringIO
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from uuid import uuid4

from openpyxl import load_workbook
from playwright.sync_api import sync_playwright, expect

cfg = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, db, check, schema = (cfg[k] for k in ('base','db','check','schema'))
check(urlsplit(base).hostname in ('localhost','127.0.0.1')
      and re.fullmatch(r'pos42_[a-z0-9_]+_test', schema)
      and db('SELECT DATABASE()') == [[schema]], 'isolated database on loopback')
check(db('SELECT COUNT(*) FROM T_sales') == [['5']], 'phase 2 fixture confirmed')
cid, invoice, today = db("SELECT r.customer_id, r.sale_id, CURDATE() FROM T_customer_receivables r "
                         "JOIN T_sales s ON s.sale_id=r.sale_id WHERE s.invoice_number='81202'")[0]
db(f"UPDATE T_customer_receivables SET due_date='{today}' WHERE sale_id={invoice}; "
   f"UPDATE T_people SET comments='POS42_INTERNAL_PRIVATE' WHERE person_id={cid};")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                         args=['--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    with b.new_context(viewport={'width':390,'height':844}, service_workers='block') as ctx:
        ctx.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
        page = ctx.new_page()
        page.goto(base+'/login')
        page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
        page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: not url.endswith('/login'))
        aging = base+'/customers/receivables?q=TEST-P1&filter=today&sort=name'
        snapshot = lambda: db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_collection_receipts,T_inventory,T_pos_cash_movements')
        baseline = snapshot()
        check(page.goto(aging).ok, 'debtor filter visible on mobile')
        expect(page.locator('#receivables-table tbody tr')).to_have_count(1)
        data = ctx.request.get(aging+'&format=json').json()
        check(data['count'] == 1 and Decimal(data['overdue']) == 0
              and Decimal(data['rows'][0]['today']) == 400, 'due today is not overdue')
        with page.expect_download() as dl:
            page.get_by_role('link',name='تنزيل المدينين CSV').click()
        c = list(csv.reader(StringIO(dl.value.path().read_text(encoding='utf-8-sig'), newline='')))
        xres = ctx.request.get(aging+'&format=xlsx&page=2')
        book = load_workbook(BytesIO(xres.body()))
        try:
            sheet = book.active
            check(xres.ok and 'no-store' in xres.headers['cache-control'] and sheet.sheet_view.rightToLeft
                  and sheet.max_row == len(c) == 4 and Decimal(c[1][1]) == Decimal(str(sheet['B2'].value)) == 400
                  and Decimal(c[3][6]) == Decimal(str(sheet['G4'].value)) == 400
                  and 'POS42_INTERNAL_PRIVATE' not in str(c), 'filtered exports match visible Arabic totals across pages')
        finally:
            book.close()
        check(ctx.request.get(aging.replace('filter=today','filter=overdue')+'&format=json').json()['count'] == 0,
              'today cannot appear in overdue-only result')
        db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
        try:
            check(ctx.request.get(aging+'&format=csv').status == 403, 'export requires sales report permission')
        finally:
            db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('reports_sales',1,'office')")
        check(snapshot() == baseline, 'aging and downloads do not change financial data')
        collect = base+f'/collections/collect/{invoice}'
        check(page.goto(collect).ok and 'test-p1 customer' in page.locator('.pos-credit-kicker').inner_text().casefold(),
              'collection identifies chosen customer and debt')
        amount = page.locator('#collection-amount')
        amount.fill('50.25')
        expect(page.locator('#collection-projected-amount')).to_have_text('349.75')
        amount.fill('400.01')
        expect(page.locator('#collection-projected-amount')).to_have_text('—')
        amount.fill('50.25')
        check(snapshot() == baseline, 'preview never writes money or stock')
        key = page.locator('[name=request_key]').input_value()
        page.locator('.pos-credit-entry button[type=submit]').click()
        page.wait_for_url('**/collections/receipt/*')
        expect(page.locator('.pos-credit-detail')).to_contain_text('349.75')
        check('400.00' in page.locator('.pos-credit-detail').inner_text()
              and '50.25' in page.locator('.pos-credit-detail').inner_text(),
              'receipt includes before, paid and remaining amounts')
        check(db('SELECT COUNT(*) FROM T_sales') == [['5']]
              and db(f"SELECT amount,balance_after FROM T_customer_collection_receipts WHERE request_key='{key}'")
                    == [['50.25','349.75']], 'exact cash receipt without adding a sale')
        page.emulate_media(media='print')
        expect(page.locator('.pos-credit-receipt button')).to_be_hidden()
        check(page.pdf().startswith(b'%PDF-'), 'collection receipt renders a printable PDF')
    b.close()
