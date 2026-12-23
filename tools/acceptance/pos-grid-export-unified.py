#!/usr/bin/env python3
"""Real table/chart/label exports, using a disposable HTTP and DB fixture."""
import json, os, zipfile, re
from pathlib import Path
from runpy import run_path
from playwright.sync_api import sync_playwright
from urllib.parse import urlsplit
from xml.etree import ElementTree as E
f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, today, scalar=f['h'],f['today'],f['scalar']
out=Path('/tmp/pos-grid-output');out.mkdir(exist_ok=True)
def save(page, locator, name):
    with page.expect_download(timeout=30000) as download:
        locator.click()
    path=out/name
    download.value.save_as(str(path))
    return path
def excel(path):
    with zipfile.ZipFile(path) as z:
        assert z.testzip() is None
        return '\n'.join(z.read(n).decode() for n in z.namelist() if n.endswith('.xml'))
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True, viewport={'width':1280,'height':900})
    page.on('pageerror',lambda e:print('BROWSER ERROR:',e,flush=True))
    page.route('**/*',lambda r:r.continue_() if urlsplit(r.request.url).hostname in ('127.0.0.1','localhost') else r.abort())
    page.goto(h.base+'/login')
    page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    page.goto(h.base+'/items')
    page.wait_for_function("window.posGridExport && document.querySelector('.export [data-type=pdf]')")
    page.locator('.export button').first.click()
    page.locator('.export [data-type=pdf]').first.click()
    page.locator('#pos-grid-export-generate').click()
    page.locator('#pos-grid-export-download').wait_for(state='visible',timeout=30000)
    pdf=save(page,page.locator('#pos-grid-export-download'),'items.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'items use real shared PDF')
    page.locator('#pos-grid-export-close').click()
    page.locator('.export button').first.click()
    x=save(page,page.locator('.export [data-type=excel]').first,'items.xlsx')
    xml=excel(x);h.check('rightToLeft="1"' in xml and 'Fixture' in xml,'items use real RTL Excel with data')
    page.goto(h.base+'/customers')
    page.wait_for_function("window.posGridExport && document.querySelector('.export [data-type=excel]')")
    page.locator('.export button').first.click()
    x=save(page,page.locator('.export [data-type=excel]').first,'customers.xlsx')
    h.check('POS42Reconciliation' in excel(x),'customer directory uses native Excel')
    page.goto(h.base+'/purchase-fx')
    page.wait_for_function("window.posGridExport")
    page.locator('.pos-grid-export-menu summary').first.click()
    x=save(page,page.locator('[data-grid-format=xlsx]').first,'fx.xlsx')
    h.check('YER' in excel(x),'exchange rates export from administrative grid')
    page.goto(h.base+f'/reports/graphical_summary_sales/{today}/{today}/complete/all/0')
    page.locator('#graphical-excel').wait_for()
    x=save(page,page.locator('#graphical-excel'),'graph.xlsx')
    h.check('rightToLeft="1"' in excel(x),'graphical report exports native Arabic Excel')
    item=scalar("SELECT item_id FROM T_items WHERE item_number='2000000000015'")
    page.locator('#graphical-print-launch').click()
    page.locator('#graphical-print-generate').click()
    page.locator('#graphical-print-download').wait_for(state='visible',timeout=30000)
    pdf=save(page,page.locator('#graphical-print-download'),'graph.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'graphical report renders vector PDF')
    page.goto(h.base+f'/items/generateBarcodes/{item}')
    page.wait_for_function("document.querySelector('[data-download]')?.href.startsWith('blob:')",timeout=30000)
    pdf=save(page,page.locator('[data-download]'),'labels.pdf')
    h.check(pdf.read_bytes().startswith(b'%PDF'),'item barcode route renders actual PDF')
    browser.close()
print('UNIFIED EXPORT ACCEPTANCE COMPLETE')

# Final acceptance: multiple pages, visible columns, literal identifiers and
# workbook numbers; permissions, no unexpected writes, and real offline PDF.
from subprocess import run
from decimal import Decimal
from urllib.error import HTTPError
from openpyxl import load_workbook
import unicodedata
loc=int(f['fixture']['loc'])
for i in range(1,23):
    name=f'اختبار الطباعة PRINT-AUDIT-{i:02d}'
    barcode=f'{100+i:013d}'
    fields={'name':name,'category':'PRINT-AUDIT','item_number':barcode,'description':'',
            'tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':1,'qty_per_pack':1,
            'unit_price':321+i,'cost_price':135+i,'reorder_level':0,'pack_name':'piece',f'quantity_{loc}':3}
    h.json_ok(h.post('items/save',fields,h.request('items')),f'isolated export catalog row {i}')
from urllib.parse import urlencode
probe=json.loads(h.request('items/search?'+urlencode(dict(search='PRINT-AUDIT',offset=0,limit=10,stock_location=loc))))
h.check(probe['total']==22 and len(probe['rows'])==10,'server returns expected paged search subset',probe['total'])
snapshot=f['checksums']()
snapshot_items=h.db('CHECKSUM TABLE T_items,T_item_quantities')
def file_text(path):
    text=run(['pdftotext','-layout',str(path),'-'],check=True,capture_output=True).stdout.decode()
    return ''.join(c for c in unicodedata.normalize('NFKC',text) if unicodedata.category(c)!='Cf')
def no_browser_chrome(path):
    text=file_text(path)
    return not any(s in text.lower() for s in ['http://','https://','herd','127.0.0.1'])
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True,viewport={'width':1280,'height':900})
    page.route('**/*',lambda r:r.continue_() if urlsplit(r.request.url).hostname in ('127.0.0.1','localhost') else r.abort())
    page.goto(h.base+'/login')
    page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    page.goto(h.base+'/items');page.wait_for_function("window.posGridExport && $('#table').data('bootstrap.table')")
    page.evaluate("()=>{window.print=()=>{throw Error('legacy page print is prohibited')};$('#table').bootstrapTable('refreshOptions',{pageSize:10});$('#table').bootstrapTable('hideColumn','cost_price')}")
    page.evaluate("$('#table').bootstrapTable('resetSearch','PRINT-AUDIT')")
    try: page.wait_for_function("$('#table').bootstrapTable('getOptions').searchText==='PRINT-AUDIT' && $('#table').bootstrapTable('getOptions').totalRows===22",timeout=12000)
    except Exception:
        print('GRID STATE',page.evaluate("()=>{let o=$('#table').bootstrapTable('getOptions');return [o.searchText,o.totalRows,o.pageSize,$('#table').bootstrapTable('getData').length]}"),flush=True);raise
    h.check(page.evaluate("$('#table').bootstrapTable('getData').length")<22,'visible page contains fewer rows than filtered catalog')
    page.locator('.export button').first.click()
    path=save(page,page.locator('.export [data-type=excel]').first,'items-filtered.xlsx')
    book=load_workbook(path)
    sheet=book.worksheets[1]
    cells=[cell for row in sheet.iter_rows() for cell in row]
    markers={m for cell in cells for m in re.findall(r'PRINT-AUDIT-\d{2}',str(cell.value))}
    h.check(markers=={f'PRINT-AUDIT-{i:02d}' for i in range(1,23)} and sheet.max_row==23,'Excel contains every matching item exactly once across server pages')
    h.check('0000000000101' in [cell.value for cell in cells] and any(cell.value==322 and cell.data_type=='n' for cell in cells),'leading-zero barcode preserved and price stored as a true number')
    h.check('135' not in str([cell.value for cell in sheet[1]]) and 'التكلفة' not in ' '.join(str(cell.value) for cell in sheet[1]),'Excel excludes hidden cost column')
    page.locator('.export button').first.click();page.locator('.export [data-type=pdf]').first.click()
    page.locator('#pos-grid-export-generate').click();page.locator('#pos-grid-export-download').wait_for(state='visible',timeout=30000)
    path=save(page,page.locator('#pos-grid-export-download'),'items-filtered.pdf');text=file_text(path)
    h.check(all(text.count(f'PRINT-AUDIT-{i:02d}')==1 for i in range(1,23)) and 'Fixture Milk' not in text and no_browser_chrome(path),'filtered PDF contains exact full catalog scope with no browser page')
    page.locator('#pos-grid-export-close').click()
    # Workbook text must never execute even when a label begins with "=".
    with page.expect_download() as dl:
        page.evaluate("""()=>window.posGridExport.writeWorkbook(window.posGridExport.documentFor('Literal cells',[{title:'Name'},{title:'Value',numeric:true}],[['=1+1','22']]),'literal.xlsx')""")
    path=out/'literal.xlsx';dl.value.save_as(str(path));literal=load_workbook(path).worksheets[1]
    h.check(literal['A2'].value=='=1+1' and literal['A2'].data_type!='f' and literal['B2'].value==22,'XLSX never executes label text as a formula')
    # Existing deep links still open native PDF, with their exact filters.
    cid=f['cid']; day=str(today)
    path=f'customers/activity/{cid}?kind=collections&format=print&channel=bank&from={day}&to={day}'
    page.set_viewport_size({'width':390,'height':844})
    page.goto(h.base+'/'+path);page.wait_for_function("window.posPrintCore")
    page.evaluate("()=>{window.print=()=>{throw Error('legacy page print is prohibited')}}")
    page.locator('#print-statement').click()
    page.locator('#statement-pdf-generate').click()
    page.locator('#statement-pdf-download').wait_for(state='visible',timeout=30000)
    pdf=save(page,page.locator('#statement-pdf-download'),'old-activity-native.pdf')
    text=file_text(pdf)
    h.check('POS42-WALLET-5000' in text and 'POS42-CASH-10000' not in text and no_browser_chrome(pdf),'legacy customer activity link produces filtered native PDF')
    page.locator('#statement-pdf-close').click()
    page.goto(h.base+'/purchase-supplier-reports');page.wait_for_function("window.posPrintCore")
    page.locator('#financial-print-launch').click()
    path=save(page,page.locator('#financial-print-dialog [data-print-part=excel]'),'supplier-report.xlsx')
    h.check(load_workbook(path).worksheets[1].sheet_view.rightToLeft or 'rightToLeft="1"' in excel(path),'supplier report exports a native RTL workbook')
    page.locator('#financial-print-generate').click()
    page.locator('#financial-print-download').wait_for(state='visible',timeout=30000)
    path=save(page,page.locator('#financial-print-download'),'supplier-report.pdf')
    h.check(no_browser_chrome(path) and re.search('[\u0600-\u06ff]',file_text(path)) is not None,'supplier report native PDF contains Arabic without browser chrome')
    browser.close()
# All routes share authorization and validate model content, including zero rows.
for path in ('customers/receivables','customers/collectionQueue','supplier-payables','purchase-fx','fx-retail?tab=sources','fx-retail?tab=attention','fx-retail?tab=history','quick_receipts','items/negativeStock','items/inventoryDeficitPeriods'):
    url=path+('&' if '?' in path else '?')+'format=pdf-data'
    doc=json.loads(h.request(url))
    h.check(doc['version']==1 and doc['rtl'] and isinstance(doc['sections'][0]['rows'],list),f'authorized native export model {path}')
filtered=json.loads(h.request('customers/receivables?q=POS42Reconciliation&format=pdf-data'))
values={k:h.money(v) for section in filtered['sections'] if section['type']=='summary' for k,v in section['values']}
h.check(len(filtered['sections'][0]['rows'])==1 and Decimal(45000) in values.values(),'filtered receivables export matches reconciled 45,000 balance')
f['fixture']['switch']('cashier_a')
for path in ('customers/receivables','customers/collectionQueue','supplier-payables','purchase-fx','fx-retail?tab=sources','quick_receipts','items/inventoryDeficitPeriods'):
    try:
        denied=h.request(path+('&' if '?' in path else '?')+'format=pdf-data')
        try: secure=json.loads(denied).get('version')!=1
        except json.JSONDecodeError: secure=True
    except HTTPError as error: secure=error.code in (401,403,404)
    h.check(secure,'restricted cashier denied '+path)
f['fixture']['switch']('admin')
h.check(snapshot==f['checksums']() and snapshot_items==h.db('CHECKSUM TABLE T_items,T_item_quantities'),'all print/export actions preserve source financial and item records')
print('FINAL EXPORT INTEGRATION COMPLETE')
