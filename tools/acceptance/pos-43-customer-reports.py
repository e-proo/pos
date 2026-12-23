#!/usr/bin/env python3
"""POS-43 reports through HTTP/Chromium after unified acceptance on a fresh loopback DB."""
import csv
import json
import os
import re
from decimal import Decimal
from html import unescape
from io import BytesIO, StringIO
from pathlib import Path
from runpy import run_path
from urllib.parse import urlencode
from urllib.request import Request
from xml.etree import ElementTree as ET
from zipfile import ZipFile

from playwright.sync_api import sync_playwright

f = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, cid, today, yesterday, full, mixed, ret, opening = (
    f[k] for k in ('h', 'cid', 'today', 'yesterday', 'full', 'mixed', 'ret', 'opening')
)
prefix = f'customers/activity/{cid}'
canary = 'POS43-PRIVATE-NOTES'
h.db(f"UPDATE T_people SET comments='{canary}' WHERE person_id={cid}")
before = f['checksums']()
ns = {'s': 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'}


def path(kind, **filters):
    return prefix + '?' + urlencode({'kind':kind, **filters})


def download(kind, format, **filters):
    req = Request(h.base + '/' + path(kind, format=format, **filters))
    with h.http.open(req, timeout=30) as resp:
        assert 'no-store' in resp.headers['Cache-Control']
        assert f'customer-report-{cid}-{kind}.{format}' in resp.headers['Content-Disposition']
        return resp.read()


def rows(kind, format='csv', **filters):
    data = download(kind, format, **filters)
    if format == 'csv':
        assert data.startswith(b'\xef\xbb\xbf')
        return list(csv.reader(StringIO(data.decode('utf-8-sig'))))
    with ZipFile(BytesIO(data)) as zipfile:
        assert zipfile.testzip() is None
        root = ET.fromstring(zipfile.read('xl/worksheets/sheet1.xml'))
    assert root.find('s:sheetViews/s:sheetView', ns).get('rightToLeft') == '1'
    assert root.find('.//s:f', ns) is None
    matrix = []
    for row in root.findall('s:sheetData/s:row', ns):
        matrix.append([c.findtext('s:v', default='', namespaces=ns) if c.get('t') != 'inlineStr'
                       else c.findtext('s:is/s:t', default='', namespaces=ns) for c in row.findall('s:c', ns)])
    return matrix


dates = {'from': str(today), 'to': str(today)}
def compare(kind, n, **filters):
    c = rows(kind, **filters)
    x = rows(kind, 'xlsx', **filters)
    screen = h.request(path(kind, **filters))
    h.check(c == x and canary not in str(c) + str(x) + screen
            and len(re.findall(r'data-document=', screen)) == n, f'POS-43 {kind}: same rows in screen/CSV/RTL XLSX without notes')
    return c, screen


sales, _ = compare('sales', 2, **dates)
ids = {int(r[0]): r for r in sales[-2:]}
h.check([Decimal(v) for v in ids[full][4:]] == [30000,0,30000,10000,15000]
        and ids[mixed][3] == 'مختلط' and [Decimal(v) for v in ids[mixed][4:]] == [20000,5000,15000,0,15000],
        'POS-43 sales: 50,000 turnover and 5,000 original paid; later 10,000 is separate')
collections, screen = compare('collections', 2, **dates)
h.check({(r[3], Decimal(r[5])) for r in collections[-2:]} == {('محافظ وبنوك', Decimal(5000)),('نقدًا', Decimal(10000))}
        and 'POS42-WALLET-5000' in screen and 'POS42-OPEN' in screen,
        'POS-43 receipts separate channels, date, payment reference and opening source')
only_bank, screen = compare('collections', 1, channel='bank', search='POS42-WALLET-5000', **dates)
h.check(only_bank[-1][4] == 'POS42-WALLET-5000' and '10000.00' not in str(only_bank),
        'POS-43 exact CSV/XLSX scope follows bank, reference and period filters')
returns, screen = compare('returns', 1, **dates)
h.check(int(returns[-1][0]) == ret and int(returns[-1][3]) == full
        and [Decimal(v) for v in returns[-1][5:8]] == [5000,0,5000]
        and f'/sales/receipt/{full}' in unescape(screen), 'POS-43 return document and original sale are linked; no cash refund guessed', (ret, full, returns[-1], re.findall(r'href="[^"]*sales/receipt[^"]*"', screen)))
aging, screen = compare('aging', 0)
h.check([Decimal(r[1]) for r in aging[2:]] == [45000,0,15000,15000,0,0,0,0,15000]
        and 'data-aging="undated"' in screen, 'POS-43 aging uses exact customer; 45,000 = 15,000 each today/future/undated')
statement = json.loads(h.request(f'customers/statement/{cid}?format=json'))
h.check(Decimal(statement['outstanding']) == 45000, 'POS-43 receivable statement matches the aging report')
compare('collections', 0, **{'from': str(yesterday), 'to': str(yesterday)})
h.check('لا توجد عمليات مطابقة' in h.request(path('collections', search='no-such-reference')), 'POS-43 empty state is explicit')
for filters in ({'channel':'check'}, {'from':'2026-02-30'}, {'page':'10001'}, {'format':'json'}, {'to[]':'wrong'},
                {'search[]':'wrong'}, {'from':str(today), 'to':str(yesterday)}):
    h.check(f['forbidden'](lambda: h.request(path('collections', **filters)), 400), f'POS-43 invalid filters rejected: {filters}')
h.check(f['forbidden'](lambda: h.request('customers/activity/9999999?format=xlsx'), 404), 'POS-43 absent customer fails closed')

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],
                                args=['--no-zygote','--disable-dev-shm-usage','--disable-background-networking','--no-proxy-server','--disable-breakpad'])
    with browser.new_context(service_workers='block') as context:
        context.route('**/*', lambda r: r.continue_() if r.request.url.startswith(h.base+'/') else r.abort())
        page = context.new_page()
        page.goto(h.base+'/login')
        page.locator('#input-username').fill('admin')
        page.locator('input[name=password]').fill('pointofsale')
        page.locator('#submit-button').click()
        page.wait_for_url(lambda url: not url.rstrip('/').endswith('/login'))
        page.wait_for_load_state('load')
        for width in (320,390,1280):
            page.set_viewport_size({'width':width,'height':850})
            response = page.goto(h.base + '/' + path('collections', channel='bank', **dates))
            h.check(response.ok and page.locator('html').get_attribute('dir') == 'rtl'
                    and page.evaluate('document.documentElement.scrollWidth <= innerWidth')
                    and page.get_by_text('POS42-WALLET-5000', exact=True).count() == 1,
                    f'POS-43 Arabic report usable at {width}px without horizontal overflow')
        page.locator('#print-statement').click()
        link = page.locator('#statement-pdf-dialog').get_attribute('data-url')
        h.check('format=pdf-data' in link and 'channel=bank' in link
                and page.locator('[name=scope][value=report]').is_checked(), 'POS-43 native print navigation keeps active filter')
        page.locator('#statement-pdf-close').click()
        page.goto(h.base + '/' + path('collections', format='print', channel='bank', **dates))
        page.emulate_media(media='print')
        h.check(page.locator('.report-controls').first.is_hidden() and page.pdf().startswith(b'%PDF-'),
                'POS-43 actual browser PDF renders with controls hidden')
    browser.close()
h.check(f['checksums']() == before, 'POS-43 report reads, downloads, and print do not change financial or inventory tables')

# Employee has the module but not the distinct financial report grant. This fixture also
# separates collection document permissions (requires Sales module) from report access.
emp = int(f['fixture']['a']) if 'fixture' in f else int(h.db("SELECT person_id FROM T_employees WHERE username='cashier_a'")[0][0])
h.db(f"INSERT INTO T_grants (permission_id,person_id,menu_group) VALUES ('customers',{emp},'home')")
f['fixture']['switch']('cashier_a')
for format in ('html','csv','xlsx','print'):
    h.check(f['forbidden'](lambda: h.request(path('collections', format=format)), 403), f'POS-43 no report grant denies {format}')
f['fixture']['switch']('admin')

# Move only the synthetic original sale's display date to prove receipts are not
# filtered by the original invoice date. The posted receipt keeps its real date.
h.db(f"UPDATE T_sales SET sale_time='{yesterday} 10:00:00' WHERE sale_id={full}")
previous = {'from':str(yesterday), 'to':str(yesterday)}
h.check(rows('sales', **previous)[-1][0] == str(full)
        and rows('sales', **dates)[-1][0] == str(mixed)
        and {Decimal(r[5]) for r in rows('collections', **dates)[-2:]} == {5000, 10000}
        and rows('collections', **previous)[-1][0] == 'رقم المستند',
        'POS-43 original sale and later collections use separate report dates')

# A test-only bulk fixture verifies page size and hard limits without creating real receipts.
h.db(f"INSERT INTO T_customer_collection_receipts (request_key,opening_id,employee_id,amount,balance_after,received_at,channel,reference_code) "
     f"SELECT UUID(),{opening},1,1,0,'{today} 12:00:00','cash','' FROM seq_1_to_5001")
screen = h.request(path('collections', channel='cash'))
h.check(screen.count('data-document=') == 25 and 'data-report-total="count"' in screen
        and 'page=2' in unescape(screen), 'POS-43 large report paginates without truncating period totals')
for format in ('csv','xlsx','print'):
    h.check(f['forbidden'](lambda: h.request(path('collections', channel='cash', format=format)), 422),
            f'POS-43 {format} refuses over-limit result instead of exporting a partial report')
print('POS-43 administrative reports acceptance complete.', flush=True)
