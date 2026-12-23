#!/usr/bin/env python3
"""Specialized thermal layout regression using the production shared PDF renderer."""
import json,os,re,unicodedata
from pathlib import Path
from subprocess import run
root=Path(__file__).resolve().parent
out=Path(os.environ.get('POS_NATIVE_RENDER_OUTPUT','/tmp/pos-native-receipt-render'));out.mkdir(parents=True,exist_ok=True)
data=json.loads(run([os.environ.get('POS_PHP','php'),str(root/'pos-print-core.php')],check=True,capture_output=True).stdout)
data.update(title='إيصال بيع آجل',subtitle='POS 77',receiptStyle=True,paper='thermal-58',currency='YER',period='2026-12-23 09:15:00',sections=[
    {'type':'summary','compact':True,'values':[['العميل','سالم مثال']]},
    {'type':'table','columns':['الصنف','الكمية','السعر','المجموع'],'rows':[['حليب مستورد طويل الاسم','2','1,500.00','3,000.00']],
     'weights':[3,1,1.6,1.8],'numeric':[1,2,3],'stackedFirst':False},
    {'type':'summary','compact':True,'emphasizeLast':True,'values':[['الإجمالي النهائي','3,000.00'],['المدفوع','1,000.00'],['المتبقي على الحساب','2,000.00']]},
])
def render(model,key):
    path=out/(key+'.pdf')
    run(['node',str(root/'pos-print-core-render.cjs'),str(path)],input=json.dumps(model).encode(),check=True)
    txt=run(['pdftotext','-layout',str(path),'-'],check=True,capture_output=True).stdout.decode()
    txt=''.join(c for c in unicodedata.normalize('NFKC',txt) if unicodedata.category(c)!='Cf')
    info=run(['pdfinfo',str(path)],check=True,capture_output=True).stdout.decode()
    # Test the actual PDF raster rather than only the palette constant.
    from PIL import Image
    png=out/(key+'-page')
    run(['pdftoppm','-r','90','-png','-f','1','-singlefile',str(path),str(png)],check=True,capture_output=True)
    image=Image.open(str(png)+'.png').convert('RGB')
    assert all(r==g==b for r,g,b in image.getdata()), 'receipt must be monochrome'
    return txt,info
for font in ('tajawal','ibm-plex','noto-sans','cairo'):
    for paper in ('thermal-58','thermal-80','a4'):
        txt,info=render({**data,'printFont':font,'paper':paper},font+'-'+paper)
        assert 'سالم مثال' in txt and '3,000.00' in txt and '1,000.00' in txt and '2,000.00' in txt and 'الكمية' in txt
        assert all(word in txt for word in ['حليب','مستورد','طويل','الاسم'])
        assert not re.search(r'https?://|Herd',txt,re.I)
        assert re.search(r'^Pages:\s+1$',info,re.M)
        print('PASS',font,paper,'Arabic, totals, long name, quantity header, clean PDF',flush=True)
long_data=json.loads(json.dumps(data))
long_data['sections'][1]['rows']=[[f'صنف طويل {i:03d}','2','1,500.00','3,000.00'] for i in range(1,46)]
txt,info=render(long_data,'long-receipt')
assert int(re.search(r'^Pages:\s+(\d+)',info,re.M)[1])>1
assert len(re.findall(r'صنف',txt))==45+len(re.findall(r'الصنف',txt)) and all(len(re.findall(r'طويل\s+'+f'{i:03d}'+r'(?!\d)',txt))==1 for i in range(1,46)) and txt.count('3,000.00')==46
print('PASS thermal multipage receipt with 45 products and no omitted or repeated rows',flush=True)
