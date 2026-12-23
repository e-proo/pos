#!/usr/bin/env python3
"""Multipage native-print matrix with real local font embedding and PDF geometry.
Requires Node dependencies, Poppler pdftotext, PyMuPDF and fontTools. No DB.
"""
import os,re,json,unicodedata,subprocess,io
from pathlib import Path
import fitz
from fontTools.ttLib import TTFont
root=Path(__file__).resolve().parents[2]
output=Path(os.environ.get('POS_EXPANDED_PRINT_OUTPUT','/tmp/pos-expanded-font-matrix'))
output.mkdir(exist_ok=True)
renderer=root/'tools/acceptance/pos-print-core-render.cjs'
fonts=('tajawal','ibm-plex','noto-sans','cairo')
base=dict(version=1,title='إيصال بيع آجل',subtitle='POS 77',scopeLabel='',period='2026-12-23 09:15:00',rtl=True,storeName='بقالة التجربة',address='حي السلام',phone='77777777',logo='',currency='YER',page='صفحة',sections=[])
cases=0
def render(model,key,markers,paper,receipt):
    global cases
    path=output/(key+'.pdf')
    subprocess.run(['node',str(renderer),str(path)],input=json.dumps(model).encode(),check=True,capture_output=True)
    raw=subprocess.run(['pdftotext','-layout',str(path),'-'],check=True,capture_output=True).stdout.decode()
    txt=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
    doc=fitz.open(path)
    assert len(doc)>1, (key,'not multipage',len(doc))
    width={'thermal-58':58,'thermal-80':80,'a4':297 if model.get('orientation')=='landscape' else 210}[paper]*72/25.4
    assert all(abs(p.rect.width-width)<.6 for p in doc), (key,'width')
    assert all(len(re.findall(r'(?<!\w)'+re.escape(m)+r'(?!\w)',txt))==1 for m in markers), (key,'row markers missing or repeated',[m for m in markers if len(re.findall(r'(?<!\w)'+re.escape(m)+r'(?!\w)',txt))!=1])
    assert txt.count('سالم مثال')==1 and 'الإجمالي' in txt and 'بالكامل' in txt,(key,'Arabic shaping/footer')
    assert not re.search(r'https?://|\bHerd\b|localhost',txt,re.I),(key,'browser chrome')
    assert re.findall(r'(?<![0-9,])3,000\.00(?![0-9])',txt)==['3,000.00']*len(markers), (key,'row totals')
    final_total='330,000.00' if receipt else '450,000.00'
    assert txt.count(final_total)==1 and txt.count('2,000.00')==1,(key,'final totals')
    assert txt.count('الكمية')>=len(doc)-1,(key,'repeated headings')
    if receipt: assert txt.count('328,000.00')==1,(key,'paid amount')
    expected_family='POS Print '+dict(zip(fonts,'ABCD'))[model['printFont']]
    embedded=[TTFont(io.BytesIO(doc.extract_font(font[0])[3])) for font in doc[0].get_fonts() if font[3]=='POSPrint']
    assert len(embedded)==2,(key,'embedded Regular and Bold')
    assert all(font['name'].getDebugName(1)==expected_family for font in embedded),(key,'wrong font file embedded')
    assert {font['name'].getDebugName(2) for font in embedded}=={'Regular','Bold'},(key,'embedded styles')
    # Check every page is nonempty, and all glyph images remain within its page.
    for page in doc:
        raw_page=page.get_text('dict')
        spans=[span for block in raw_page['blocks'] for line in block.get('lines',[]) for span in line['spans']]
        assert spans,(key,'blank page',page.number)
        for span in spans:
            b=fitz.Rect(span['bbox'])
            assert b.x0>=-1 and b.y0>=-1 and b.x1<=page.rect.width+1 and b.y1<=page.rect.height+1,(key,'span outside page',page.number,span['text'],b)
        if receipt:
            pix=page.get_pixmap(matrix=fitz.Matrix(.5,.5),alpha=False)
            assert pix.n==3
            samples=pix.samples
            assert all(samples[i]==samples[i+1]==samples[i+2] for i in range(0,len(samples),3)),(key,'non-monochrome')
    assert len(doc[-1].get_text().strip())>0
    cases+=1
    print('PASS',key,'pages',len(doc), 'records',len(markers),'font',expected_family,'no overflow',flush=True)
for font in fonts:
    for paper in ('thermal-58','thermal-80','a4'):
        # 110 long item rows ensure every page size needs pagination.
        marks=[f'R{i:04d}' for i in range(1,111)]
        model={**base,'printFont':font,'paper':paper,'receiptStyle':True,'sections':[
            {'type':'summary','compact':True,'values':[['العميل','سالم مثال']]},
            {'type':'table','columns':['الصنف','الكمية','السعر','المجموع'],'rows':[[f'حليب مستورد طويل الاسم {m}','2','1,500.00','3,000.00'] for m in marks],'weights':[3,1,1.6,1.8],'numeric':[1,2,3],'stackedFirst':False},
            {'type':'summary','compact':True,'emphasizeLast':True,'values':[['الإجمالي النهائي','330,000.00'],['المدفوع','328,000.00'],['المتبقي على الحساب','2,000.00']]},
            {'type':'text','text':'التسوية بعد السداد بالكامل'}]}
        render(model,f'receipt-{font}-{paper}',marks,paper,True)
    for orientation in ('portrait','landscape'):
        marks=[f'T{i:04d}' for i in range(1,151)]
        # Dense multipage A4 table, 150 records.
        model={**base,'title':'كشف حساب العميل','printFont':font,'paper':'a4','orientation':orientation,'receiptStyle':False,'sections':[
            {'type':'summary','values':[['العميل','سالم مثال']]},
            {'type':'table','title':'كشف الأصناف','columns':['الصنف','الكمية','السعر','الإجمالي'],'rows':[[f'حليب مستورد {m}','2','1,500.00','3,000.00'] for m in marks],'weights':[3,1,1.6,1.8],'numeric':[1,2,3]},
            {'type':'summary','values':[['الإجمالي النهائي','450,000.00'],['المتبقي على الحساب','2,000.00']]},
            {'type':'text','text':'التسوية بعد السداد بالكامل'}]}
        render(model,f'table-{font}-{orientation}',marks,'a4',False)
print('MATRIX: ',cases,'multipage PDFs',flush=True)
