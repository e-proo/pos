#!/usr/bin/env python3
"""Full statement and table PDF regression without a database or browser."""
import base64
import json
import os
from pathlib import Path
from subprocess import run
import unicodedata

root = Path(__file__).resolve().parent
repo = root.parents[1]
out = Path(os.environ.get('POS_ARABIC_PDF_OUTPUT', '/tmp/pos-arabic-report-tests'))
out.mkdir(parents=True, exist_ok=True)
checks = 0
def check(ok, label):
    global checks
    assert ok, label
    checks += 1
    print('PASS ' + label, flush=True)
def pdf_text(pdf):
    text = run(['pdftotext', '-layout', str(pdf), '-'], check=True, capture_output=True).stdout.decode()
    return ''.join(c for c in unicodedata.normalize('NFKC', text) if unicodedata.category(c) != 'Cf')

for font in ('tajawal', 'ibm-plex', 'noto-sans', 'cairo'):
    report = {
        'scope':'all', 'printFont':font, 'rtl':True, 'title':'كشف حساب العميل',
        'scopeLabel':'الكشف التفصيلي وسجل العمليات', 'storeName':'بقالة التجربة',
        'customerName':'سالم مثال', 'address':'المكلا - حي السلام', 'phone':'77777777',
        'logo':'data:image/png;base64,'+base64.b64encode((repo/'public/images/logo.png').read_bytes()).decode(),
        'period':'من تاريخ 2026-12-01 إلى تاريخ 2026-12-23 (شامل)', 'currency':'YER',
        'summary':[['الرصيد قبل الفترة','0.00'],['ديون الفواتير','6,500.00'],
                   ['المحصّل','1,900.00'],['خصم المرتجعات','0.00'],['الرصيد الختامي','4,600.00']],
        'ledger':{'title':'سجل العمليات','empty':'','columns':['التاريخ','النوع','المرجع','الحركة المالية','الرصيد الجاري'],
                  'rows':[['2026-12-19 01:02:11','دين فاتورة','POS 8','1,500.00','1,500.00'],
                          ['2026-12-21 10:50:00','دين فاتورة','POS 9','5,000.00','6,500.00'],
                          ['2026-12-22 09:30:00','سند قبض','#123','-1,900.00','4,600.00']]},
        'details':{'title':'تفاصيل المشتريات والمرتجعات',
                   'note':'تظهر المشتريات النقدية للمراجعة. يُضاف إلى المديونية الجزء غير المدفوع فقط.',
                   'empty':'','columns':['الصنف','الكمية','سعر الوحدة','الخصم','الصافي قبل الضريبة المضافة'],
                   'documents':[{'title':'فاتورة · آجل بالكامل','reference':'POS 8','occurredAt':'2026-12-19 01:02:11',
                                  'original':'','rows':[['حليب مستورد','3','500.00','0.00%','1,500.00']],
                                  'totals':[['إجمالي الفاتورة','1,500.00'],['المدفوع عند الشراء','0.00'],['الدين عند الشراء','1,500.00']]}]},
        'page':'صفحة'
    }
    pdf = out/(font+'.pdf')
    run(['node',str(root/'pos-statement-pdf-render.cjs'),str(pdf)],input=json.dumps(report).encode(),check=True)
    text=pdf_text(pdf)
    for word in ('سالم مثال','بقالة التجربة','بالكامل','الحركة المالية','حي السلام'):
        check(word in text,font+' statement correctly spells '+word)
    for token in ('2026-12-01','2026-12-23','2026-12-19 01:02:11','POS 8','#123','-1,900.00','4,600.00'):
        check(token in text,font+' statement preserves '+token)
    info=run(['pdfinfo',str(pdf)],check=True,capture_output=True).stdout.decode()
    check('A4' in info,font+' statement is a valid A4 PDF')
    table=out/(font+'-table.pdf')
    run(['node',str(root/'pos-print-font-table.cjs'),font,str(table)],check=True)
    text=pdf_text(table)
    for word in ('سالم مثال','بالكامل','بقالة','المالية','-1,900.00','4,600.00'):
        check(word in text,font+' table PDF preserves '+word)

print(f'Full PDF checks: {checks}',flush=True)
