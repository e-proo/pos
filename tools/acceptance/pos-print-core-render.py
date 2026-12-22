#!/usr/bin/env python3
"""Validate actual shared-renderer files across paper sizes, directions and font choices."""
import json, os, re, unicodedata
from pathlib import Path
from subprocess import run
root = Path(__file__).resolve().parent
out = Path(os.environ.get('POS_PRINT_CORE_OUTPUT', '/tmp/pos-print-core-test'))
out.mkdir(parents=True, exist_ok=True)
doc = json.loads(run([os.environ.get('POS_PHP','php'), str(root/'pos-print-core.php')], check=True, capture_output=True).stdout)
checks = 0
def check(value, label):
    global checks
    assert value, label
    checks += 1
    print('PASS', label, flush=True)
def render(data, key):
    file = out/(key+'.pdf')
    run(['node', str(root/'pos-print-core-render.cjs'), str(file)], input=json.dumps(data).encode(), check=True)
    raw = run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
    text = ''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
    info = run(['pdfinfo',str(file)],check=True,capture_output=True).stdout.decode()
    check(not any(x in text.lower() for x in ['http://','https://','herd','localhost']), key+' no URL or browser chrome')
    return text,info
for font in ('tajawal','ibm-plex','noto-sans','cairo'):
    for paper, orientation, width in [('a4','portrait',595),('a4','landscape',842),('thermal-58','portrait',164),('thermal-80','portrait',227)]:
        key = f'{font}-{paper}-{orientation}'
        text,info = render({**doc,'paper':paper,'orientation':orientation,'printFont':font},key)
        check(re.search(r'^Pages:\s+1$',info,re.M),key+' one page')
        actual = float(re.search(r'Page size:\s+([\d.]+)',info)[1])
        check(abs(actual-width)<1,key+' correct paper width')
        if paper.startswith('thermal'):
            height = float(re.search(r'Page size:\s+[\d.]+ x ([\d.]+)',info)[1])
            check(280 <= height < 820,key+' content-sized roll length')
            check('الكمية' in text,key+' compact Arabic heading without broken word')
        check('سالم مثال' in text and 'بقالة التجربة' in text and 'بالكامل' in text,key+' correct Arabic shaping')
        check('1,234.50' in text and '-10.00' in text and '1,224.50' in text,key+' numeric values intact')
        check(all(word in text for word in ['حليب','مستورد','طويل','الاسم']),key+' product text wraps without truncation')
        check('2026-12-23' in text,key+' date preserved')
# Multipage A4: all rows, repeated headings and document-owned page numbers.
large = {**doc,'sections':[dict(doc['sections'][0], rows=[[f'صنف {i:03d}', '1','2.00'] for i in range(1,151)])]}
text,info = render(large,'multipage')
pages = int(re.search(r'^Pages:\s+(\d+)',info,re.M)[1])
check(pages > 1, 'multipage report generated')
check(len(re.findall(r'صنف \d{3}',text))==150, 'all 150 rows present exactly once')
check(text.count('الإجمالي')>=pages, 'header repeated across pages')
check('150' in text and f'{pages} / {pages}' in text, 'last record and footer present')
english = {**doc, 'rtl':False,'storeName':'Local Shop','title':'Customer receipt','subtitle':'Sam Example','scopeLabel':'','address':'Main Street','page':'Page',
    'sections':[{'type':'table','columns':['Item','Qty','Total'],'rows':[['Whole milk','2','12.00']]}]}
text,info=render(english,'english')
check('Local Shop' in text and 'Whole milk' in text and '12.00' in text,'English left-to-right content intact')
print(f'Core PDF checks: {checks}',flush=True)
