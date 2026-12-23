#!/usr/bin/env python3
"""Owner preference, Arabic font assets and PDF acceptance on a disposable fixture."""
import http.cookiejar
import json
import os
from pathlib import Path
from html import unescape
from runpy import run_path
from subprocess import run
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPCookieProcessor
import unicodedata
from decimal import Decimal

root=Path(__file__).resolve().parent
f=run_path(str(root/'pos-statement-pdf.py'))
h,cid,snapshot=(f[k] for k in ('h','cid','snapshot'))
before=snapshot()
path='office/print-settings'
report=f'customers/statementPrint/{cid}?range=all&format=pdf-data&scope=all'
out=Path(os.environ.get('POS_PRINT_FONT_OUTPUT','/tmp/pos-print-font-tests'))
out.mkdir(parents=True,exist_ok=True)
def selected():
    return h.db("SELECT value FROM T_app_config WHERE `key`='pos_print_font'")
def check_font(page,key):
    page=unescape(page)
    return f'data-pos-print-font="{key}"' in page and f'js/print-fonts/{key}.js' in page
page=h.request(path)
h.check(selected()==[] and check_font(page,'tajawal') and 'office/print-settings' in unescape(h.request('office')),
        'existing/unconfigured stores default to Tajawal without migration')
h.check(len(h.re.findall(r'name="print_font"',page))==4 and h.re.search(r'value="tajawal"\s+checked',page),
        'settings expose exactly four choices with Tajawal selected')
h.check(json.loads(h.request(report))['printFont']=='tajawal','PDF data uses the default before the first settings save')
try:
    h.request(path,{'print_font':'cairo'})
    raise AssertionError('missing CSRF accepted')
except HTTPError as error:
    h.check(error.code in (400,403) and selected()==[],'settings reject missing CSRF and leave default unchanged')
for font in ('tajawal','ibm-plex','noto-sans','cairo'):
    page=h.request(path)
    saved=h.post(path,{'print_font':font},page)
    h.check(selected()==[[font]] and check_font(saved,font) and h.re.search(r'value="'+font+r'"\s+checked',saved),
            f'{font}: save, redirect, selected choice and asset are consistent')
    statement=h.request(f'customers/statementPrint/{cid}?range=all')
    h.check(check_font(statement,font) and check_font(h.request('sales/receipt/1'),font),
            f'{font}: customer statement and sales receipt use the same stored font')
    data=json.loads(h.request(report))
    h.check(data['printFont']==font and h.money(data['summary'][-1][1])==Decimal('10999.75'),
            f'{font}: PDF obtains current server preference and reconciled balance')
    data.update(storeName='بقالة التجربة',customerName='سالم مثال',address='شارع السوق، اليمن',phone='777123456')
    pdf=out/(font+'.pdf')
    run(['node',str(root/'pos-statement-pdf-render.cjs'),str(pdf)],input=json.dumps(data).encode(),check=True)
    content=run(['pdftotext','-layout',str(pdf),'-'],check=True,capture_output=True).stdout.decode()
    logical=''.join(c for c in unicodedata.normalize('NFKC',content) if unicodedata.category(c) != 'Cf')
    h.check('10,999.75' in content and '-5,000.00' in content and 'سالم مثال' in logical and 'بقالة التجربة' in logical and 'آجل' in logical
            and 'الرصيد الجاري' in logical,'actual PDF renders Arabic and exact financial values: '+font)
    report_fonts=run(['pdffonts',str(pdf)],check=True,capture_output=True).stdout.decode()
    h.check('POSPrint' in report_fonts and 'CID TrueType' in report_fonts and all('yes' in line for line in report_fonts.splitlines()[2:] if 'CID TrueType' in line),'local font embedded in real PDF: '+font)
    h.check('window.posRegisterPrintFont("' + font + '"' in h.request(f'js/print-fonts/{font}.js'),
            'selected font is served locally: '+font)
    table_pdf=out/(font+'-table.pdf')
    run(['node',str(root/'pos-print-font-table.cjs'),font,str(table_pdf)],check=True)
    table_text=run(['pdftotext','-layout',str(table_pdf),'-'],check=True,capture_output=True).stdout.decode()
    table_logical=''.join(c for c in unicodedata.normalize('NFKC',table_text) if unicodedata.category(c) != 'Cf')
    h.check('4,600.00' in table_text and '-1,900.00' in table_text and all(word in table_logical for word in ('سالم مثال','بالكامل','بقالة','المالية')),
            'table PDF adapter preserves Arabic spelling and signed values: '+font)
for bad in ('other','../tajawal','', {'print_font[]':'tajawal'}):
    try:
        h.post(path,bad if isinstance(bad,dict) else {'print_font':bad},h.request(path))
        raise AssertionError('invalid font saved')
    except HTTPError as error:
        h.check(error.code==422 and selected()==[['cairo']],'unsupported/array font rejected without changing preference')
# Give an ordinary cashier Office access but not full admin rights; the explicit gate must still deny.
person=h.db("SELECT person_id FROM T_employees WHERE username='cashier_a'")[0][0]
h.db(f"INSERT IGNORE INTO T_grants(permission_id,person_id,menu_group) VALUES('office',{person},'home')")
admin_http,admin_tokens=h.http,h.csrf_token
h.http=build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()),h.LocalRedirect())
h.csrf_token={}
h.post('login',{'username':'cashier_a','password':'CashierTest123!'},h.request('login'))
try:
    try:
        h.request(path)
        raise AssertionError('non-admin settings page available')
    except HTTPError as error:
        h.check(error.code==403,'non-admin with Office access still denied print preferences')
    try:
        h.post(path,{'print_font':'tajawal'},h.request('office'))
        raise AssertionError('non-admin changed setting')
    except HTTPError as error:
        h.check(error.code==403 and selected()==[['cairo']],'non-admin write denied')
finally:
    h.http,h.csrf_token=admin_http,admin_tokens
h.post(path,{'print_font':'tajawal'},h.request(path))
h.check(selected()==[['tajawal']] and snapshot()==before,'reset to Tajawal; financial and inventory records unchanged')
