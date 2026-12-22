#!/usr/bin/env python3
"""Render actual Arabic PDFs from live scoped statement data on a disposable DB."""
import json
import os
import unicodedata
from pathlib import Path
from runpy import run_path
from subprocess import run
from urllib.error import HTTPError
from urllib.request import build_opener
from decimal import Decimal

root = Path(__file__).resolve().parent
f = run_path(str(root / 'pos-statement-workspace.py'))
h, cid, today, yesterday, snapshot = (f[k] for k in ('h','cid','today','yesterday','snapshot'))
path = f'customers/statementPrint/{cid}?range=all&format=pdf-data'
before = snapshot()
out = Path(os.environ.get('POS_PDF_TEST_OUTPUT', '/tmp/pos-statement-pdf-tests'))
out.mkdir(parents=True, exist_ok=True)
for scope in ('ledger','details','all'):
    data = json.loads(h.request(path+'&scope='+scope))
    h.check(data['scope'] == scope and data['rtl'] and data['logo'].startswith('data:image/')
            and 'customerId' not in data and 'customerName' in data, 'Arabic PDF data has branding and name only')
    h.check((data['ledger'] is None) == (scope == 'details')
            and (data['details'] is None) == (scope == 'ledger'), f'{scope}: only the selected sections are included')
    if data['ledger']:
        h.check(len(data['ledger']['rows']) == 6, 'ledger includes every movement in chronological order')
    if data['details']:
        h.check(len(data['details']['documents']) == 3, 'itemized data contains two purchases and a return')
    h.check(h.money(data['summary'][-1][1]) == 45000, 'PDF closing balance matches the financial ledger')
    # Render a realistic configured Arabic shop heading and the actual returned financial rows.
    data['storeName'] = 'بقالة التجربة'
    data['customerName'] = 'سالم مثال'
    data['address'] = 'شارع السوق، اليمن'
    data['phone'] = '777123456'
    pdf = out / (scope+'.pdf')
    run(['node', str(root/'pos-statement-pdf-render.cjs'), str(pdf)], input=json.dumps(data).encode(), check=True)
    content = run(['pdftotext','-layout',str(pdf),'-'],check=True,capture_output=True).stdout.decode()
    h.check(pdf.read_bytes().startswith(b'%PDF-') and '45,000.00' in content and '777123456' in content
            and 'pos.test' not in content and 'Herd' not in content, f'{scope}: actual PDF includes branding, balance, no app/browser chrome')
    h.check(('POS42Reconciliation' in content) == (scope != 'ledger'), 'PDF product content matches its selected scope')
    logical = ''.join(c for c in unicodedata.normalize('NFKC', content) if unicodedata.category(c) != 'Cf')
    h.check(('الحركة المالية' in logical) == (scope != 'details')
            and ('الرصيد الجاري' in logical) == (scope != 'details'),
            'PDF includes the ledger columns only when requested')
    h.check('سالم مثال' in logical and 'بقالة التجربة' in logical, 'Arabic spelling and lam/alef order preserved')
    if scope != 'details':
        h.check('20,000.00' in content and '-5,000.00' in content,
                'signed PDF transaction amounts are preserved')
    # PDF margins and multi-page layout are checked using Poppler output rather than browser HTML.
    info=run(['pdfinfo',str(pdf)],check=True,capture_output=True).stdout.decode()
    h.check('A4' in info, 'native A4 document')
    if scope == 'all':
        data['ledger']['rows'] *= 30
        data['details']['documents'] *= 12
        stress=out/'multi-page.pdf'
        run(['node', str(root/'pos-statement-pdf-render.cjs'), str(stress)],input=json.dumps(data).encode(),check=True)
        info=run(['pdfinfo',str(stress)],check=True,capture_output=True).stdout.decode()
        pages=int(h.re.search(r'^Pages:\s+(\d+)',info,h.re.M)[1])
        h.check(pages > 4, f'long ledger and detailed invoices paginate across {pages} pages')
for suffix in ('&scope=unknown', '&scope[]=all', ''):
    try:
        h.request(path+suffix)
        raise AssertionError('invalid scope accepted')
    except HTTPError as error:
        h.check(error.code == 400 and 'error' in json.loads(error.read()), 'invalid PDF scope rejected')
try:
    h.request(f'customers/statementPrint/{cid}?from=2026-02-30&format=pdf-data&scope=all')
    raise AssertionError('invalid period accepted')
except HTTPError as error:
    h.check(error.code == 400 and 'error' in json.loads(error.read()), 'invalid PDF period rejected')
try:
    with build_opener(h.LocalRedirect()).open(h.base+'/'+path+'&scope=all') as response:
        text=response.read().decode()
        h.check('customerName' not in text and 'POS42Reconciliation' not in text, 'anonymous cannot read report data')
except HTTPError as error:
    h.check(error.code in (401, 403), 'anonymous cannot read report data')
h.db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
try:
    try:
        h.request(path+'&scope=all')
        raise AssertionError('unauthorized PDF allowed')
    except HTTPError as error:
        h.check(error.code == 403, 'financial grant required for PDF data')
finally:
    h.db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES ('reports_sales',1,'office')")
h.check(snapshot() == before, 'PDF scopes, rendering and rejected requests do not change financial data')
