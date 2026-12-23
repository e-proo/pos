#!/usr/bin/env python3
"""Checks identical statement data across HTML/CSV/XLSX on a local disposable DB."""
import csv
from datetime import date, timedelta
from decimal import Decimal
from io import BytesIO, StringIO
import os
from pathlib import Path
from time import monotonic
import re
from runpy import run_path
from urllib.parse import urlencode, urlsplit
from xml.etree import ElementTree as ET
from zipfile import ZipFile
from playwright.sync_api import sync_playwright, expect
from openpyxl import load_workbook

f = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, db, check, schema = (f[k] for k in ('base', 'db', 'check', 'schema'))
check(urlsplit(base).scheme == 'http' and urlsplit(base).hostname in ('127.0.0.1', 'localhost')
      and re.fullmatch(r'pos41_[a-z0-9_]+_test', schema)
      and db('SELECT DATABASE()') == [[schema]], 'dedicated loopback test schema')
check(db('SELECT COUNT(*) FROM T_sales') == [['5']]
      and db('SELECT COUNT(*) FROM T_customer_opening_balances') == [['0']],
      'pristine synthetic Phase 2 fixture')
cid, invoice_day = db('SELECT customer_id,DATE(opened_at) FROM T_customer_receivables WHERE sale_id=1')[0]
today = db('SELECT DATE(received_at) FROM T_customer_collection_receipts WHERE receipt_id=1')[0][0]
# POS-Phase2 no longer backdates the first invoice. This isolated fixture has
# already been guarded above; explicitly establish a distinct original sale
# date without moving the later receipt.
if invoice_day >= today:
    invoice_day = (date.fromisoformat(today) - timedelta(days=1)).isoformat()
    db(f"UPDATE T_sales SET sale_time='{invoice_day} 10:00:00' WHERE sale_id=1;"
       f"UPDATE T_customer_receivables SET opened_at='{invoice_day} 10:00:00' WHERE sale_id=1;"
       f"UPDATE T_sales_payments SET payment_time='{invoice_day} 10:00:00' WHERE sale_id=1 "
       "AND payment_id NOT IN(SELECT payment_id FROM T_customer_collection_receipts WHERE payment_id IS NOT NULL);")
check(cid.isdigit() and db('SELECT DATE(opened_at) FROM T_customer_receivables WHERE sale_id=1') == [[invoice_day]]
      and invoice_day < today, 'fixture has separate invoice and receipt dates')
past = (date.fromisoformat(invoice_day) - timedelta(days=1)).isoformat()
opening_ref = '=EXAMPLE(1)'
long_name = 'اختبارطباعة' * 12
db(f"INSERT INTO T_customer_opening_batches VALUES ('41000000000000000000000000000000',1,'{past} 10:00:00');"
   f"INSERT INTO T_customer_opening_balances (batch_key,customer_id,source_ref,original_due,opened_at)"
   f" VALUES ('41000000000000000000000000000000',{cid},'{opening_ref}',50,'{past} 10:00:00');"
   f"UPDATE T_people SET comments='POSITEST_PRIVATE_NOTE', phone_number='001234567', first_name='{long_name}' WHERE person_id={cid};")
snapshot = lambda: db('CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_collection_receipts,'
                      'T_customer_opening_balances,T_customer_return_credits,T_inventory,T_item_quantities')
before = snapshot()
path = f'{base}/customers/statementPrint/{cid}'
ns = {'s':'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}

def display_amount(locator):
    display = locator.inner_text().translate(str.maketrans({'٫':'.','٬':','}))
    return Decimal(re.search(r'\d[\d,]*(?:\.\d+)?', display).group().replace(',',''))

def csv_rows(res):
    check(res.ok and 'text/csv' in res.headers['content-type'] and 'no-store' in res.headers['cache-control'],
          'authorized no-store CSV response')
    check(res.body().startswith(b'\xef\xbb\xbf'), 'CSV opens UTF-8 in Excel')
    return list(csv.reader(StringIO(res.body().decode('utf-8-sig'), newline='')))

def xlsx_rows(res):
    check(res.ok and 'spreadsheetml.sheet' in res.headers['content-type'] and 'no-store' in res.headers['cache-control'],
          'authorized no-store XLSX response')
    with ZipFile(BytesIO(res.body())) as archive:
        check(archive.testzip() is None and len(archive.namelist()) == 5, 'valid XLSX package')
        root = ET.fromstring(archive.read('xl/worksheets/sheet1.xml'))
    check(root.find('s:sheetViews/s:sheetView', ns).get('rightToLeft') == '1', 'Arabic worksheet starts on the right')
    check(root.find('.//s:f', ns) is None, 'XLSX has no workbook formulas')
    parsed = []
    for row in root.findall('s:sheetData/s:row', ns):
        parsed.append([c.findtext('s:v', default='', namespaces=ns) if c.get('t') != 'inlineStr'
                       else c.findtext('s:is/s:t', default='', namespaces=ns)
                       for c in row.findall('s:c', ns)])
    return parsed

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                          args=['--no-zygote','--disable-dev-shm-usage','--disable-background-networking',
                                '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1'])
    with b.new_context() as anon:
        for fmt in ('html','csv','xlsx'):
            res = anon.request.get(path + '?' + urlencode({'format':fmt}), max_redirects=0)
            check(res.status in (302,303,401,403), f'anonymous {fmt} denied')
    with b.new_context(viewport={'width':390,'height':844}, service_workers='block') as ctx:
        ctx.route('**/*', lambda r: r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
        page = ctx.new_page()
        page.goto(base+'/login')
        page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME','admin'))
        page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD','pointofsale'))
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: not url.endswith('/login'))
        for params, expected, opening, count in [
            ({'from': today,'to': today}, Decimal(450), Decimal(650), 4),
            ({'range':'all'}, Decimal(450), Decimal(0), 6),
            ({'from': past,'to': past}, Decimal(50), Decimal(0), 1),
            ({'from': (date.fromisoformat(past)-timedelta(days=1)).isoformat(),
              'to': (date.fromisoformat(past)-timedelta(days=1)).isoformat()}, Decimal(0), Decimal(0), 0),
        ]:
            check(page.goto(path+'?'+urlencode(params)).ok, 'statement screen renders '+str(params))
            expect(page.locator('html')).to_have_attribute('dir','rtl')
            expect(page.locator('tr[data-kind]')).to_have_count(count)
            c = csv_rows(ctx.request.get(path+'?'+urlencode(params|{'format':'csv'})))
            x = xlsx_rows(ctx.request.get(path+'?'+urlencode(params|{'format':'xlsx'})))
            check(Decimal(x[2][1]) == opening and Decimal(x[7][1]) == expected and len(x[9:]) == count,
                  'opening, closing and movement count are exact')
            check(display_amount(page.locator('#opening-balance')) == opening
                  and display_amount(page.locator('#closing-balance')) == expected,
                  'screen opening and closing reconcile to downloads')
            clean_csv = [[v[1:] if v == "'" + opening_ref else v for v in row] for row in c]
            check(clean_csv == x and 'POSITEST_PRIVATE_NOTE' not in page.content()+str(c)+str(x),
                  'same rows and no private notes across HTML/CSV/XLSX')
            if any(opening_ref in row for row in x):
                check(any("'" + opening_ref in row for row in c), 'CSV guards formula-like references without changing XLSX text')
            balance = opening
            for row in x[9:]:
                balance += Decimal(row[4])
                assert balance == Decimal(row[5])
            assert balance == expected
        page.set_viewport_size({'width':320, 'height':700})
        check(page.goto(path+'?range=all').ok and long_name in page.locator('.print-header').inner_text()
              and page.evaluate('document.documentElement.scrollWidth <= innerWidth'),
              'long Arabic name fits the 320px mobile viewport without cropping')
        # The implementation now prints a standalone native PDF, not the
        # whole HTML page. Check the exact user-facing downloaded bytes.
        page.locator('#print-statement').click()
        page.locator('[name=scope][value=ledger]').check()
        page.locator('#statement-pdf-generate').click()
        link=page.locator('#statement-pdf-download')
        expect(link).to_be_visible()
        with page.expect_download() as download: link.click()
        pdf=download.value.path().read_bytes()
        from subprocess import run
        pdf_text = run(['pdftotext', '-layout', '-', '-'], input=pdf,
                       capture_output=True, check=True).stdout.decode('utf-8')
        check(pdf.startswith(b'%PDF-') and re.search(r'(?<![0-9])450(?:\.00)?(?![0-9])',pdf_text)
              and re.search(r'(?<![0-9])600(?:\.00)?(?![0-9])',pdf_text)
              and 'POSITEST_PRIVATE_NOTE' not in pdf_text and '127.0.0.1' not in pdf_text,
              'actual standalone PDF contains verified closing balance and movements without notes or URL')
        page.locator('#statement-pdf-close').click()
        page.set_viewport_size({'width':390, 'height':844})
        for fmt in ('html','csv','xlsx'):
            res = ctx.request.get(path + '?' + urlencode({'from':'2026-02-30','format':fmt}))
            check(res.status == 400 and 'content-disposition' not in res.headers, f'invalid period cannot download {fmt}')
        contact_path = base+'/customers/contactExport'
        check(page.goto(base+'/customers').ok, 'customer directory renders on mobile')
        page.locator('.fixed-table-toolbar .search input').fill('001234567')
        page.locator('.fixed-table-toolbar .search input').press('Tab')
        page.wait_for_function("$('#table').bootstrapTable('getOptions').searchText === '001234567'")
        page.locator('.customer-directory-tools summary').click()
        format_picker = page.locator('#customer-contact-format')
        check(format_picker.input_value() == 'xlsx', 'directory defaults to Excel when extra exports are enabled')
        format_picker.select_option('csv')
        with page.expect_download() as download:
            page.locator('#customer-contact-export button').click()
        check(download.value.suggested_filename == 'customer-contacts.csv', 'directory exports current search')
        c = list(csv.reader(StringIO(download.value.path().read_text(encoding='utf-8-sig'), newline='')))
        x = xlsx_rows(ctx.request.get(contact_path+'?search=001234567&format=xlsx'))
        check(c == x and len(x) == 2 and len(x[1]) == 6 and x[1][2] == '001234567'
              and 'POSITEST_PRIVATE_NOTE' not in str(x), 'contact export retains leading zero and excludes private notes')
        check(len(csv_rows(ctx.request.get(contact_path+'?search=NO-MATCH-POS41'))) == 1,
              'empty search result exports header only')
        check(ctx.request.get(contact_path+'?format=pdf').status == 400, 'unsupported contact export rejected')
        db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
        try:
            for fmt in ('html','csv','xlsx'):
                res = ctx.request.get(path+'?'+urlencode({'range':'all','format':fmt}))
                check(res.status == 403 and 'content-disposition' not in res.headers, f'no financial grant denies {fmt}')
            check(ctx.request.get(contact_path+'?search=001234567').ok, 'contact export requires no financial grant')
        finally:
            db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('reports_sales',1,'office')")
        db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='customers'")
        try:
            res = ctx.request.get(contact_path+'?format=xlsx', max_redirects=0)
            check(res.status in (302, 303, 401, 403) and 'content-disposition' not in res.headers,
                  'authenticated employee without customers grant cannot download directory')
        finally:
            db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('customers',1,'home')")
        check(snapshot() == before, 'screen and exports do not write the ledger or stock')

        # Test the hard limit without using any store data.
        db(f"INSERT INTO T_sales (sale_time,customer_id,employee_id,comment,invoice_number) "
           f"SELECT '{today} 12:00:00',{cid},1,'',CONCAT('POS41-LIMIT-',seq) FROM seq_1_to_4994;"
           f"INSERT INTO T_customer_receivables (sale_id, customer_id, employee_id, original_due, opened_at) "
           "SELECT sale_id, customer_id, 1, 0.01, sale_time FROM T_sales WHERE invoice_number LIKE 'POS41-LIMIT-%';")
        exact_base = snapshot()
        start = monotonic()
        resp = ctx.request.get(path+'?range=all&format=xlsx')
        elapsed = monotonic() - start
        x = xlsx_rows(resp)
        check(len(x[9:]) == 5000 and Decimal(x[7][1]) == Decimal('499.94'),
              f'exactly 5,000 movements exported in {elapsed:.2f}s with correct closing balance')
        workbook = load_workbook(BytesIO(resp.body()), data_only=True)
        try:
            sheet = workbook.active
            check(sheet.sheet_view.rightToLeft is True and sheet.max_row == 5009
                  and Decimal(str(sheet['B8'].value)) == Decimal('499.94')
                  and sheet['B8'].data_type == 'n' and sheet['C10'].data_type == 's',
                  'independent Excel reader verifies RTL, numeric balances and text references')
        finally:
            workbook.close()
        c = csv_rows(ctx.request.get(path+'?range=all&format=csv'))
        check(len(c[9:]) == 5000 and Decimal(c[7][1]) == Decimal('499.94'),
              'CSV also accepts exactly 5,000 movements with matching balance')
        check(snapshot() == exact_base, 'maximum size exports leave financial state unchanged')
        db(f"INSERT INTO T_sales (sale_time,customer_id,employee_id,comment,invoice_number) "
           f"VALUES ('{today} 12:00:00',{cid},1,'','POS41-LIMIT-EDGE');"
           f"INSERT INTO T_customer_receivables (sale_id,customer_id,employee_id,original_due,opened_at) "
           "SELECT sale_id,customer_id,1,0.01,sale_time FROM T_sales WHERE invoice_number='POS41-LIMIT-EDGE';")
        limit_base = snapshot()
        for fmt in ('html','csv','xlsx'):
            res = ctx.request.get(path+'?'+urlencode({'range':'all','format':fmt}))
            check(res.status == 422 and 'content-disposition' not in res.headers and '5,000' in res.text(),
                  f'large statement rejects instead of exporting partial totals ({fmt})')
        check(snapshot() == limit_base, 'large-read limit leaves financial state unchanged')
    b.close()
