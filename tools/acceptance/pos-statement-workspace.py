#!/usr/bin/env python3
"""Customer statement workspace: HTTP/ledger acceptance on a fresh disposable POS database."""
import csv
from decimal import Decimal
from html import unescape
from io import StringIO, BytesIO
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from zipfile import ZipFile

fx = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, cid, today, yesterday = (fx[k] for k in ('h', 'cid', 'today', 'yesterday'))
snapshot = fx['checksums']
before = snapshot()
path = f'customers/statementPrint/{cid}'
for query, amount, count in [(f'from={today}&to={today}', 45000, 5),
                             (f'from={yesterday}&to={yesterday}', 20000, 1),
                             ('range=all', 45000, 6)]:
    for items in (0, 1):
        url = path + '?' + query + f'&items={items}'
        page = unescape(h.request(url))
        h.check('class="pos-modern"' in page and 'class="pos-nav"' in page
                and 'class="pos-workspace customer-statement"' in page
                and 'css/pos-customer-statement.css' in page and 'statement-heading' in page,
                'statement uses the authenticated POS shell and customer workspace')
        h.check(f'customers/statementPrint/{cid}" aria-current="page"' in page
                and f'customers/profile/{cid}' in page and f'customers/statement/{cid}' in page,
                'active statement tab and links to related customer pages')
        h.check(page.count('<tr role="row" data-kind=') == count
                and h.money(h.re.search(r'id="closing-balance"><bdi>(.*?)</bdi>', page)[1]) == amount,
                'ledger values and chronological row count unchanged')
        h.check('id="print-statement"' in page and f'items={items}&format=xlsx' in page
                and f'items={1-items}' in page and 'statement-date-form' in page
                and 'statement-export-excel' in page,
                'download, PDF, mode and period controls preserve the selected report')
        if query == 'range=all':
            h.check(page.count('data-document=') == (3 if items else 0),
                    'detailed mode includes two purchases and one return; summary excludes them')
        rows = list(csv.reader(StringIO(h.request(url+'&format=csv').lstrip('\ufeff'))))
        h.check(Decimal(rows[7][1]) == amount, 'display and export totals agree')
        with h.http.open(h.base+'/'+url+'&format=xlsx') as response:
            with ZipFile(BytesIO(response.read())) as archive:
                h.check(archive.testzip() is None and 'rightToLeft="1"' in archive.read('xl/worksheets/sheet1.xml').decode(),
                        'Excel is valid and right to left')
try:
    h.request(path+'?from=2026-02-30')
    raise AssertionError('invalid date accepted')
except HTTPError as error:
    body = error.read().decode()
    h.check(error.code == 400 and 'role="alert"' in body and 'id="print-statement"' not in body
            and 'customer-statement' in body, 'invalid period is displayed in the same shell without print actions')
h.check(snapshot() == before, 'viewing, filtering and exporting statements do not alter financial or inventory data')
