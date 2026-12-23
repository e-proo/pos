#!/usr/bin/env python3
"""Guard against reintroducing browser-page printing into bundled POS views."""
from pathlib import Path
import re
root=Path(__file__).resolve().parents[2]
paths=list((root/'app/Views').rglob('*.php'))+[p for p in (root/'public/js').glob('*.js')]
old_helper=root/'app/Views/partial/print_receipt.php'
legacy=[]
for path in paths:
    if path==old_helper:continue
    content=path.read_text(encoding='utf-8')
    for n,line in enumerate(content.splitlines(),1):
        if re.search(r'window\s*\.\s*print\s*\(|\bprintdoc\s*\(|(?:view|include)\s*\(\s*[\'"]partial/print_receipt',line):
            legacy.append((str(path.relative_to(root)),n))
assert not legacy, legacy
print('PASS no bundled view or local application JS calls the legacy browser-page print helper')
for name in ('invoice','tax_invoice','quote','work_order'):
    text=(root/f'app/Views/sales/{name}.php').read_text()
    assert 'partial/pos_receipt_print' in text and 'data-receipt-preview' in text and 'fixedPaper' in text
    print('PASS',name,'uses local canonical A4 preview and native PDF')
assert 'statement_pdf_dialog' in (root/'app/Views/customers/activity.php').read_text()
print('PASS old customer activity print bookmark uses the same statement PDF dialog')
# External delivery is not interactive printing; retain honest documented scope.
attachments=[]
for path in (root/'app').rglob('*.php'):
    if path.name=='dompdf_helper.php':continue
    if re.search(r'\bcreate_pdf\s*\(',path.read_text(encoding='utf-8')):
        attachments.append(str(path.relative_to(root)))
assert set(attachments)=={'app/Controllers/Sales.php','app/Plugins/WhatsAppPlugin/Libraries/SaleDocument.php'},attachments
print('SEPARATE SERVER ATTACHMENT PATHS:',', '.join(sorted(attachments)))
