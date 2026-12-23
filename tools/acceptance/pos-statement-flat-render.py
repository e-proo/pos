#!/usr/bin/env python3
"""Standalone projection + PDF page-count and Arabic regression."""
import json,os,re,unicodedata
from pathlib import Path
from subprocess import run
root=Path(__file__).resolve().parent
out=Path(os.environ.get('POS_FLAT_PDF_OUTPUT','/tmp/pos-flat-render'))
out.mkdir(parents=True,exist_ok=True)
run([os.environ.get('POS_PHP','php'),str(root/'pos-statement-flat.php'),str(out/'normal.json'),str(out/'wide.json')],check=True)
def render(data,name):
    path=out/(name+'.pdf')
    run(['node',str(root/'pos-statement-pdf-render.cjs'),str(path)],input=json.dumps(data).encode(),check=True)
    text=run(['pdftotext','-layout',str(path),'-'],check=True,capture_output=True).stdout.decode()
    text=''.join(c for c in unicodedata.normalize('NFKC',text) if unicodedata.category(c)!='Cf')
    info=run(['pdfinfo',str(path)],check=True,capture_output=True).stdout.decode()
    return text,info
data=json.loads((out/'normal.json').read_text())
for font in ['tajawal','ibm-plex','noto-sans','cairo']:
    data['printFont']=font
    text,info=render(data,font)
    assert re.search(r'^Pages:\s+1$',info,re.M), (font,info)
    assert 'سالم مثال' in text and 'بقالة التجربة' in text and '10,650.00' in text and '#30' in text
    assert 'TEST-' not in text and '2026-12-20 09:15:00' in text
    assert len(re.findall(r'صنف تجربة',text))==13
    print('PASS',font,'13 items + collection + financial totals in one A4 page')
wide=json.loads((out/'wide.json').read_text())
text,info=render(wide,'wide')
assert '841.89 x 595.28' in info and 'الضريبة' in text and 'الخصم' in text
print('PASS landscape all-column report')
