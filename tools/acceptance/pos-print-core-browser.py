#!/usr/bin/env python3
"""The actual reusable dialog + local PDF scripts on a disposable HTTP fixture."""
import json, os, re, threading, unicodedata
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from subprocess import run
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[2]
php = os.environ.get('POS_PHP', 'php')
data = json.loads(run([php, str(root/'tools/acceptance/pos-print-core.php')], check=True,capture_output=True).stdout)
labels = {'title':'طباعة المستند','select':'اختر المحتوى','error':'تعذر تجهيز المستند','preparing':'جاري التجهيز',
          'ready':'المستند جاهز','generate':'تجهيز PDF','cancel':'إغلاق','view':'فتح PDF','download':'تحميل PDF'}
options = {'printId':'fixture-print', 'launchId':'launch', 'pdfDataUrl':'/pdf',
           'choices':{'all':'الكل','summary':'الملخص'}, 'selectedScope':'all','labels':labels,'filename':'fixture.pdf'}
snippet = """function esc($s,$context='html'){return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');}
extract(json_decode($argv[1],true,512,JSON_THROW_ON_ERROR)); require $argv[2];"""
dialog = run([php,'-r',snippet,json.dumps(options),str(root/'app/Views/partial/pos_print_dialog.php')],check=True,capture_output=True).stdout.decode()
assets = {
    '/jspdf.js': root/'node_modules/jspdf/dist/jspdf.umd.min.js',
    '/autotable.js': root/'node_modules/jspdf-autotable/dist/jspdf.plugin.autotable.min.js',
    '/bidi.js': root/'node_modules/bidi-js/dist/bidi.min.js',
}
for asset in ['js/pos-print-fonts.js','js/pos-pdf-text.js','js/pos-print-core.js','js/print-fonts/tajawal.js','css/pos-print-dialog.css','css/pos-workspace.css']:
    assets['/'+asset]=root/'public'/asset
scripts = [key for key in assets if key.endswith('.js')]
html = ('<!doctype html><html lang="ar" dir="rtl" data-pos-print-font="tajawal"><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width,initial-scale=1">'
        '<link rel="stylesheet" href="/css/pos-workspace.css"><link rel="stylesheet" href="/css/pos-print-dialog.css">'
        + ''.join(f'<script defer src="{script}"></script>' for script in scripts)
        + '<body><button id="launch">طباعة</button><p>UI_ONLY http://not-in-document.test Herd</p>'+dialog+'</body></html>').encode()
class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        path = urlsplit(self.path).path
        if path == '/':
            body, kind, status = html, 'text/html; charset=utf-8', 200
        elif path == '/pdf':
            scope = parse_qs(urlsplit(self.path).query).get('scope',[''])[0]
            if scope == 'summary':
                body, kind, status = json.dumps({'error':'لا توجد صلاحية'}).encode(), 'application/json', 403
            elif scope == 'all':
                body, kind, status = json.dumps(data).encode(), 'application/json', 200
            else:
                body, kind, status = b'{}', 'application/json', 400
        elif path in assets:
            body, kind, status = assets[path].read_bytes(), 'text/css' if path.endswith('.css') else 'application/javascript', 200
        else:
            body, kind, status = b'', 'text/plain', 404
        self.send_response(status)
        self.send_header('Content-Type',kind)
        self.send_header('Content-Length',str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    def log_message(self,*args): pass
server = ThreadingHTTPServer(('127.0.0.1',0),Handler)
threading.Thread(target=server.serve_forever,daemon=True).start()
url = f'http://127.0.0.1:{server.server_port}/'
out = Path(os.environ.get('POS_PRINT_CORE_BROWSER_OUTPUT','/tmp/pos-print-core-browser'))
out.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
        args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    for width in (320,390,1280):
        page = browser.new_page(viewport={'width':width,'height':800},is_mobile=width<500,has_touch=width<500,accept_downloads=True)
        errors=[]
        page.on('pageerror',lambda error: errors.append(str(error)))
        page.route('**/*',lambda route: route.continue_() if route.request.url.startswith((url,'blob:','data:')) else route.abort())
        page.goto(url)
        page.locator('#launch').click()
        panel=page.locator('#fixture-print-dialog')
        expect(panel).to_be_visible()
        assert panel.bounding_box()['width'] <= width
        assert page.locator('#fixture-print-generate').bounding_box()['height']>=44
        page.locator('#fixture-print-generate').click()
        expect(page.locator('#fixture-print-download')).to_be_visible(timeout=20000)
        with page.expect_download() as download:
            page.locator('#fixture-print-download').click()
        file=out/f'{width}.pdf'
        download.value.save_as(str(file))
        text=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',text) if unicodedata.category(c)!='Cf')
        assert 'سالم مثال' in text and '1,224.50' in text and 'UI_ONLY' not in text and 'Herd' not in text and 'http://' not in text
        page.locator('[name=scope][value=summary]').check()
        expect(page.locator('#fixture-print-download')).to_be_hidden()
        page.locator('#fixture-print-generate').click()
        expect(page.locator('#fixture-print-status')).to_have_text('لا توجد صلاحية')
        expect(page.locator('#fixture-print-download')).to_be_hidden()
        page.locator('[name=scope][value=all]').check()
        page.locator('#fixture-print-generate').click()
        expect(page.locator('#fixture-print-download')).to_be_visible(timeout=20000)
        page.locator('#fixture-print-close').click()
        expect(panel).to_be_hidden()
        page.locator('#launch').click()
        expect(page.locator('#fixture-print-download')).to_be_hidden()
        assert not errors, errors
        print(f'PASS {width}px: shared dialog, native download, denied scope, retry, close/reopen, touch target and no URL',flush=True)
        page.close()
    browser.close()
server.shutdown()
