#!/usr/bin/env python3
"""Actual browser regression for meaningful shared field widths, disposable DB."""
import os
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

h=run_path(str(Path(__file__).with_name('pos-phase1.py')))
base,schema=h['base'],h['schema']
check,db,request,post,fdata,json_ok=(h[k] for k in ('check','db','request','post','fdata','json_ok'))
check(urlsplit(base).hostname=='127.0.0.1' and schema.startswith('pos_field_widths_') and db('SELECT DATABASE()')==[[schema]],'isolated database')
check(db('SELECT COUNT(*) FROM T_employees')==[['1']],'fresh isolated employees')
post('login',{'username':'admin','password':'pointofsale'},request('login'))
cfg=fdata(request('config'),'locale_config_form')
cfg.update(language='ar-EG:arabic',number_locale='en_US',currency_code='YER',currency_symbol='ر.ي',currency_decimals='0',quantity_decimals='0',tax_decimals='2',cash_decimals='0',timezone='Asia/Aden')
cfg.pop('date_or_time_format',None)
json_ok(post('config/saveLocale',cfg,request('config')),'Arabic fixture')
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
    errors=[]
    pg=browser.new_page(viewport={'width':1280,'height':900})
    pg.route('**/*',lambda r:r.continue_() if r.request.url.startswith((base+'/', 'blob:', 'data:')) else r.abort())
    pg.on('pageerror',lambda error:errors.append(str(error)))
    pg.set_default_timeout(15000)
    pg.goto(base+'/login')
    pg.fill('#input-username','admin');pg.fill('[name=password]','pointofsale');pg.click('#submit-button');pg.wait_for_url('**/home')

    def open_modal(module,action):
        pg.goto(base+'/'+module)
        pg.locator(f'.modal-dlg[data-href="{action}"]').first.click()
        form=pg.locator('.modal:visible form').first
        expect(form).to_be_visible()
        return form

    def close_modal():
        pg.locator('.modal:visible .bootstrap-dialog-close-button button').first.click()
        expect(pg.locator('.modal:visible')).to_have_count(0)

    def dimensions(control):
        return control.evaluate("""e=>{const w=e.closest('.pos-field-compact,.pos-field-normal,.pos-field-wide')||e;
            return {kind:w.dataset.posAutoFieldSize||['pos-field-compact','pos-field-normal','pos-field-wide'].find(c=>w.classList.contains(c))||'',width:w.getBoundingClientRect().width,height:e.getBoundingClientRect().height,control:e.getBoundingClientRect().width,parent:w.parentElement.clientWidth};}""")

    item=open_modal('items','items/view')
    cost=item.locator('[name=cost_price]').first
    name=item.locator('[name=name]').first
    for width in (900,1280):
        pg.set_viewport_size({'width':width,'height':900})
        expect(cost).to_be_visible()
        v=dimensions(cost);n=dimensions(name)
        check(v['kind']=='pos-field-compact' and 90<=v['width']<=176.5,f'{width} numeric item cost compact',v)
        check(n['kind']!='pos-field-compact' and n['width']>v['width'],f'{width} item name has more space',n)
        check(pg.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),f'{width} no page spill')
    for width in (360,390):
        pg.set_viewport_size({'width':width,'height':900})
        v=dimensions(cost);check(v['height']>=44 and v['width']<=v['parent']+2,f'{width} phone price fits/touch target',v)
    close_modal()

    pg.set_viewport_size({'width':1280,'height':900})
    expense=open_modal('expenses','expenses/view')
    amount=expense.locator('[name=amount]').first
    v=dimensions(amount)
    check(v['kind']=='pos-field-compact' and 90<=v['width']<=176.5,'expense amount and currency suffix sized together',v)
    close_modal()

    pg.goto(base+'/purchase-fx')
    rate=pg.locator('#fx-rate')
    expect(rate).to_be_visible()
    v=dimensions(rate)
    check(v['kind']=='pos-field-compact' and v['width']<=176.5,'supplier FX rate short',v)
    pg.goto(base+'/sales')
    check(pg.locator('#add_item_form').get_attribute('data-pos-form-variant')=='compact','register retains dense form')
    check(pg.locator('#add_item_form [data-pos-auto-field-size]').count()==0,'no auto sizing inside dense register')
    result=pg.evaluate("""async()=>{const host=document.createElement('div');host.innerHTML='<form id="width-fixture" class="form-horizontal"><input name="quantity" value="5"><input name="description" value="Long text"><input name="token" type="hidden" value="x"><select class="pos-field-wide" name="currency"><option>SAR</option></select></form>';document.body.append(host);const form=host.querySelector('form'),before=JSON.stringify([...new FormData(form)]);await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));const actual={same:before===JSON.stringify([...new FormData(form)]),quantity:form.querySelector('[name=quantity]').classList.contains('pos-field-compact'),description:!form.querySelector('[name=description]').classList.contains('pos-field-compact'),explicit:form.querySelector('select').classList.contains('pos-field-wide')&&!form.querySelector('select').classList.contains('pos-field-normal')};host.remove();return actual;}""")
    check(all(result.values()), 'dynamic styling preserves form values and explicit wide intent',result)
    check(not errors,'no browser JavaScript exceptions',errors)
    browser.close()
