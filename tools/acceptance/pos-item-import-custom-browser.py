#!/usr/bin/env python3
"""Real Excel template selection, import and package scan acceptance on disposable POS."""
import base64
import os
from pathlib import Path
from runpy import run_path
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, check = h['base'], h['schema'], h['db'], h['check']
request, post, fdata, json_ok = (h[k] for k in ('request','post','fdata','json_ok'))
assert h['urlsplit'](base).hostname == '127.0.0.1'
assert schema.startswith(('pos_import_','pos_units_')) and db('SELECT DATABASE()') == [[schema]]
post('login', {'username':'admin','password':'pointofsale'}, request('login'))
locale = request('config')
settings = fdata(locale,'locale_config_form')
settings.update(language='ar-EG:arabic',number_locale='en_US',currency_code='YER',currency_symbol='ر.ي',
                currency_decimals='0',quantity_decimals='0',tax_decimals='2',cash_decimals='0',timezone='Asia/Aden')
settings.pop('date_or_time_format',None)
json_ok(post('config/saveLocale',settings,locale),'Arabic / YER fixture')
rate = request('purchase-fx')
rate_fields = fdata(rate,'purchase-fx-form')
rate_fields.update(currency='SAR',rate='450',source_reference='IMPORT-FIXTURE-'+uuid4().hex[:8])
post('purchase-fx/record',rate_fields,rate)
unique=uuid4().hex[:10]
barcode='000'+unique
pack='P'+unique
carton='C'+unique
name='استيراد تجريبي '+unique

def download(page, button):
    with page.expect_download() as info:
        button.click()
    path=info.value.path()
    return base64.b64encode(path.read_bytes()).decode()

def headers(page,data):
    return page.evaluate("""b => {const book=XLSX.read(b,{type:'base64'});return XLSX.utils.sheet_to_json(book.Sheets[book.SheetNames[0]],{header:1})[0]}""",data)

with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    for width in (390,1280):
        context=browser.new_context(viewport={'width':width,'height':900},accept_downloads=True,service_workers='block')
        context.route('**/*',lambda route: route.continue_() if route.request.url.startswith((base+'/','blob:','data:')) else route.abort())
        page=context.new_page();page.set_default_timeout(12000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
        page.goto(base+'/login');page.locator('#input-username').fill('admin');page.locator('[name=password]').fill('pointofsale');page.locator('#submit-button').click();page.wait_for_url('**/home')
        page.goto(base+'/items');page.locator('button[data-href="items/csvImport"]').click()
        form=page.locator('.modal:visible #csv_form');expect(form).to_be_visible()
        page.wait_for_function('() => !!window.XLSX && !!window.posItemImport')
        short=headers(page,download(page,form.locator('#item_import_template')))
        full=headers(page,download(page,form.locator('#item_import_template_full')))
        check('الوحدة 1 - الاسم' in short and 'الوحدة 1 - الباركود' in short and 'الوحدة 2 - الاسم' not in short and 'تكلفة الوحدة الأساسية (ريال سعودي)' in short,f'{width}px short has first package slot')
        check('الوحدة 12 - الباركود' in full and 'تكلفة الوحدة الأساسية (ريال سعودي)' in full,f'{width}px full covers every package and foreign cost')
        form.locator('.pos-item-import-custom summary').click()
        while form.locator('[data-import-field]:checked').count(): form.locator('[data-import-field]:checked').first.uncheck()
        for field in ('Item Name','Cost SAR','Unit Price','Barcode','HSN','Purchase Unit'):
            form.locator(f'[data-import-field][value="{field}"]').check()
        stock_field=form.locator('[data-import-field][value^="location_"]').first
        stock_field.check()
        form.locator('[data-import-unit-count]').select_option('2')
        expect(form.locator('[data-import-unit-extras]')).to_be_visible()
        check(page.evaluate('document.documentElement.scrollWidth <= innerWidth + 2'),f'{width}px no horizontal page overflow')
        custom=download(page,form.locator('#item_import_template_custom'))
        columns=headers(page,custom)
        check('رمز HSN' in columns and 'تكلفة الوحدة الأساسية (ريال سعودي)' in columns and 'سعر التكلفة' not in columns and 'التصنيف' not in columns and 'الوحدة 2 - الباركود' in columns,f'{width}px custom contains selected columns only',columns)
        if width==1280:
            values={'اسم الصنف':name,'تكلفة الوحدة الأساسية (ريال سعودي)':'2','سعر البيع':'1100','الباركود':barcode,
                    'رمز HSN':'0102','وحدة المخزون الأساسية':'حبة','رقم وحدة الشراء الافتراضية':'2','الوحدة 1 - الاسم':'باكيت',
                    'الوحدة 1 - عدد وحدات الأساس':'10','الوحدة 1 - الباركود':pack,
                    'الوحدة 2 - الاسم':'كرتون','الوحدة 2 - عدد وحدات الأساس':'100','الوحدة 2 - الباركود':carton}
            values[next(x for x in columns if x.startswith('الكمية في:'))]='600'
            filled=page.evaluate("""({b,values})=>{const book=XLSX.read(b,{type:'base64',cellStyles:true});const s=book.Sheets[book.SheetNames[0]],cols=XLSX.utils.sheet_to_json(s,{header:1})[0];for(let c=0;c<cols.length;c++){if(Object.hasOwn(values,cols[c]))s[XLSX.utils.encode_cell({r:1,c})]={t:'s',v:values[cols[c]],z:'@'};}return XLSX.write(book,{type:'base64',bookType:'xlsx',compression:true,cellStyles:true});}""",{'b':custom,'values':values})
            form.locator('#file_path').set_input_files({'name':'custom.xlsx','mimeType':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','buffer':base64.b64decode(filled)})
            expect(form.locator('[data-import-review]')).to_have_attribute('data-state','ready')
            check(db(f"SELECT COUNT(*) FROM T_items WHERE item_number='{barcode}'")==[['0']],'review never writes')
            with page.expect_response(lambda r:r.request.method=='POST' and '/items/importCsvFile' in r.url) as response:
                page.locator('.modal:visible #submit').click()
            received=response.value.json()
            check(received.get('success') is True,'actual custom workbook import succeeds',received)
            expect(form.locator('[data-import-review]')).to_have_attribute('data-state','complete')
            page.locator('.modal:visible #submit').click()
            expect(form).to_be_hidden()
            item=db(f"SELECT item_id,cost_price,unit_price,hsn_code FROM T_items WHERE item_number='{barcode}'")
            check(len(item)==1 and item[0][1:]==['900.00','1100.00','0102'],'exact YER conversion and HSN',item)
            item_id=int(item[0][0])
            check(db(f"SELECT factor,barcode,sale_price IS NULL FROM T_pos_item_unit_options WHERE item_id={item_id} ORDER BY unit_key")==[['10.000',pack,'1'],['100.000',carton,'1']],'distinct package barcodes and automatic prices')
            check(db(f'SELECT SUM(quantity) FROM T_item_quantities WHERE item_id={item_id}')==[['600.000']],'one balance in base pieces')
            # A second file using an existing package barcode as its base
            # barcode is identified before saving; include the existing item.
            page.locator('button[data-href="items/csvImport"]').click()
            form=page.locator('.modal:visible #csv_form')
            expect(form).to_be_visible()
            values['الباركود']=pack
            values['اسم الصنف']='تعارض عبوة '+unique
            conflict_file=page.evaluate("""
                ({b,values})=>{const book=XLSX.read(b,{type:'base64',cellStyles:true});const s=book.Sheets[book.SheetNames[0]],cols=XLSX.utils.sheet_to_json(s,{header:1})[0];for(let c=0;c<cols.length;c++){if(Object.hasOwn(values,cols[c]))s[XLSX.utils.encode_cell({r:1,c})]={t:'s',v:values[cols[c]],z:'@'};}return XLSX.write(book,{type:'base64',bookType:'xlsx',compression:true,cellStyles:true});}
            """,{'b':custom,'values':values})
            form.locator('#file_path').set_input_files({'name':'conflict.xlsx','mimeType':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','buffer':base64.b64decode(conflict_file)})
            expect(form.locator('[data-import-review]')).to_have_attribute('data-state','blocked')
            expect(form.locator('[data-review-list]')).to_contain_text(name)
            expect(form.locator('[data-review-list]')).to_contain_text(pack)
            expect(page.locator('.modal:visible #submit')).to_be_disabled()
            check(db(f"SELECT COUNT(*) FROM T_items WHERE name='تعارض عبوة {unique}'")==[['0']],'existing package conflict does not save rows')
            page.locator('.modal:visible .close').click()
            expect(form).to_be_hidden()
            page.goto(base+'/sales')
            code=page.locator('#item');page.wait_for_function("() => !!window.jQuery && !!jQuery('#item').data('ui-autocomplete')")
            code.fill(pack);code.press('Enter')
            expect(page.locator('#cart_contents .pos-sale-line').filter(has_text=name)).to_have_count(1)
            check('11000' in page.locator('#cart_contents .pos-sale-line').filter(has_text=name).inner_text().replace(',',''),'scan imported pack with auto price')
        check(not errors,f'{width}px no browser JS exceptions',errors)
        context.close()
    browser.close()
