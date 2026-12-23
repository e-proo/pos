#!/usr/bin/env python3
"""Historical discounted/taxed returns in isolated disposable DB, via HTTP."""
from pathlib import Path
from runpy import run_path
from decimal import Decimal as D
import datetime as dt
from zoneinfo import ZoneInfo
import json,re
f=run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h,act,scalar,total,collect=(f[k] for k in ('h','act','scalar','total','collect'))
drawer=f['drawer']; loc=f['loc']; today=dt.datetime.now(ZoneInfo('Asia/Aden')).date()
act('open',{'drawer_id':drawer,'opening_cash':'10000'})
shift=int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
def config(included):
    page=h.request('config')
    form=h.fdata(page,'tax_config_form')
    form.pop('use_destination_based_tax',None); form.pop('tax_included',None)
    if included: form['tax_included']='tax_included'
    form.update(default_tax_1_rate='0',default_tax_1_name='',default_tax_2_rate='0',default_tax_2_name='')
    h.json_ok(h.post('config/saveTax',form,page),'historical tax configuration')
def customer(label):
    fields=dict(f['customer_fields'],first_name='Tax'+label,last_name='Synthetic',taxable='1')
    return int(h.json_ok(h.post('customers/save',fields,h.request('customers')),'synthetic taxable customer')['id'])
def item(sku,price,rate):
    h.json_ok(h.post('items/save',dict(name='صنف ضريبي '+sku,category='TaxFixture',item_number=sku,description='',unit_price=str(price),
        cost_price='60', **{'tax_names[]':['VAT-FIXTURE'],'tax_percents[]':[str(rate)]},
        receiving_quantity='1',qty_per_pack='1',pack_name='piece',reorder_level='0',**{f'quantity_{loc}':100}),h.request('items')),'taxed item fixture')
def balance(cid):
    return D(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'])
def sale(cid,sku,qty,discount,typ):
    page=h.post('sales/changeMode',{'mode':'sale'},h.request('sales'))
    page=h.post('sales/selectCustomer',{'customer':cid},page)
    page=h.post('sales/add',{'item':sku},page)
    line=re.search(r'id="cart_(\d+)"',page)[1]
    fields=h.fdata(page,f'cart_{line}')
    fields.update(quantity=str(qty),discount=str(discount),discount_type=str(typ),discounted_total='')
    page=h.post(f'sales/editItem/{line}',fields,page)
    checkout=h.fdata(page,'buttons_form');checkout.update(checkout_amount='0',checkout_method='cash',checkout_intent='credit')
    done=h.post('sales/complete',checkout,page);h.check('receipt_wrapper_58' in done,'discounted taxable credit sale')
    return int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}'))
def start(id,qty):
    page=h.post('sales/changeMode',{'mode':'return'},h.request('sales'))
    page=h.post('sales/add',{'item':f'POS {id}'},page)
    line=re.search(r'id="cart_(\d+)"',page)[1]
    fields=h.fdata(page,f'cart_{line}');fields.update(quantity=str(qty),discounted_total='')
    return h.post(f'sales/editItem/{line}',fields,page)
def finish(id,page,debt,refund,bank=False):
    form=h.fdata(page,'buttons_form')
    h.check(D(re.search(r'data-return-credit="([\d.]+)"',page)[1])==debt and D(re.search(r'data-return-refund="([\d.]+)"',page)[1])==refund,
        f'preview historical debt {debt} and refund {refund}')
    if refund: form.update(return_channel='bank' if bank else 'cash',return_reference='TAX-REFUND' if bank else '',return_confirmed='1')
    before=total(shift,'bank' if bank else 'cash')
    body=h.post('sales/complete',form,page)
    rid=int(scalar(f'SELECT MAX(return_sale_id) FROM T_pos_linked_returns WHERE original_sale_id={id}'))
    h.check(total(shift,'bank' if bank else 'cash')==before-refund,'real refund only impacts selected channel')
    h.check(D(scalar(f'SELECT amount FROM T_pos_linked_returns WHERE return_sale_id={rid}'))==debt+refund,'exact persisted monetary return')
    original=h.db(f'SELECT * FROM T_sales_items WHERE sale_id={id}')
    # reprint native PDF model identical committed amount
    doc=json.loads(re.search(r'<script type="application/json" data-receipt-model>(.*?)</script>',h.request(f'sales/receipt/{rid}'),re.S)[1])
    values={k:v for s in doc['sections'] if s['type']=='summary' for k,v in s['values']}
    h.check(h.money(values['قيمة المرتجع الموثقة'])==debt+refund,
            'historical reprinted PDF amount')
    return rid
# Sale 1000 less 10%, then tax 5% = 945, partial follow-up payment of 600.
config(False);item('TAX-EXCL',100,5);cid=customer('Excluded');id=sale(cid,'TAX-EXCL',10,10,0)
h.check(balance(cid)==945,'original invoice 945')
h.check(h.db(f'SELECT sale_tax_amount,tax_type FROM T_sales_taxes WHERE sale_id={id}')==[['45.0000','1']],'stored 45 excluded tax')
collect(f'collections/collect/{id}',600,'cash')
original=h.db(f'SELECT * FROM T_sales_items WHERE sale_id={id}')
originalTaxes=h.db(f'SELECT * FROM T_sales_taxes WHERE sale_id={id}')
# Change current tax configuration, catalogue tax and customer taxability after original sale.
config(True)
h.db("UPDATE T_items_taxes SET percent=25 WHERE item_id=(SELECT item_id FROM T_items WHERE item_number='TAX-EXCL')")
h.db(f'UPDATE T_customers SET taxable=0 WHERE person_id={cid}')
r1=finish(id,start(id,2),D(189),D(0))
h.check(balance(cid)==156,'part 2 returned historical 189')
r2=finish(id,start(id,4),D(156),D(222),True)
r3=finish(id,start(id,4),D(0),D(378))
h.check(balance(cid)==0,'account settled')
h.check(h.db(f'SELECT * FROM T_sales_items WHERE sale_id={id}')==original and h.db(f'SELECT * FROM T_sales_taxes WHERE sale_id={id}')==originalTaxes,'original discounted invoice and tax immutable')
h.check(D(scalar(f'SELECT SUM(amount) FROM T_pos_linked_returns WHERE original_sale_id={id}'))==945,'all returns sum to invoice paid/due amount')
h.check(D(scalar(f'SELECT SUM(sale_tax_amount) FROM T_sales_taxes WHERE sale_id IN ({r1},{r2},{r3})'))==-45,'excluded tax exactly reversed despite new configuration')
h.check(D(scalar(f'SELECT SUM(historical_return_net) FROM T_sales_items WHERE sale_id IN ({r1},{r2},{r3})'))==-900,'discounted line net exactly reversed')
# Included tax / per-unit fixed discount, price 110 less 10 x3 =300.
item('TAX-INCL',110,10);cid=customer('Included');id=sale(cid,'TAX-INCL',3,10,1)
h.check(balance(cid)==300,'included tax not added a second time')
orig_tax=D(scalar(f'SELECT SUM(sale_tax_amount) FROM T_sales_taxes WHERE sale_id={id}'))
h.check(orig_tax>0,'included tax recorded')
config(False)
rids=[finish(id,start(id,1),D(100),D(0)) for _ in range(3)]
h.check(balance(cid)==0 and D(scalar(f'SELECT SUM(sale_tax_amount) FROM T_sales_taxes WHERE sale_id IN ({",".join(map(str,rids))})'))==-orig_tax,'inclusive tax fully reversed once')
# Integer rounding across repeated units: 303 gross, 30 discount, 14 tax = 287.
item('TAX-ROUND',101,5);cid=customer('Rounding');id=sale(cid,'TAX-ROUND',3,10,0)
h.check(balance(cid)==287,'historical original rounded total 287')
rids=[finish(id,start(id,1),D(x),D(0)) for x in [96,95,96]]
h.check(balance(cid)==0 and D(scalar(f'SELECT SUM(amount) FROM T_pos_linked_returns WHERE original_sale_id={id}'))==287,'cumulative rounded allocations cannot drift')
# Group tax originally rounded once: two items 11 each, 5% gives one rial tax.
# Return in the opposite order, not both at once; one gets the rounding residual.
item('TAX-GROUP-A',11,5);item('TAX-GROUP-B',11,5);cid=customer('Group')
page=h.post('sales/changeMode',{'mode':'sale'},h.request('sales'))
page=h.post('sales/selectCustomer',{'customer':cid},page)
for sku in ['TAX-GROUP-A','TAX-GROUP-B']: page=h.post('sales/add',{'item':sku},page)
form=h.fdata(page,'buttons_form');form.update(checkout_amount='0',checkout_method='cash',checkout_intent='credit')
h.post('sales/complete',form,page)
id=int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={cid}'))
h.check(balance(cid)==23,'group tax is rounded at invoice level')
page=h.post('sales/changeMode',{'mode':'return'},h.request('sales'))
page=h.post('sales/add',{'item':f'POS {id}'},page)
lines=re.findall(r'id="cart_(\d+)"',page)
page=h.post(f'sales/deleteItem/{lines[0]}',{},page)
# Deliberately submitted price and discount must not change historical values.
fields=h.fdata(page,f'cart_{lines[1]}');fields.update(quantity='1',price='999',discount='99',discount_type='1',discounted_total='1')
page=h.post(f'sales/editItem/{lines[1]}',fields,page)
amount=D(re.search(r'data-return-credit="([\d.]+)"',page)[1])
h.check(amount in (11,12),'tampered price and discount cannot alter historical return')
ra=finish(id,page,amount,D(0)); rb=finish(id,start(id,1),23-amount,D(0))
h.check(balance(cid)==0 and D(scalar(f'SELECT SUM(sale_tax_amount) FROM T_sales_taxes WHERE sale_id IN ({ra},{rb})'))==-1,'rounded tax group fully reversed across distinct lines')
# Weight/fractional quantities under whole-riyal currency: preserve booked
# integer settlement, never silently introduce fractional cash/debt.
locale_page=h.request('config')
locale=h.fdata(locale_page,'locale_config_form')
locale.update(language='ar-EG:arabic',number_locale='en_US',currency_symbol='ر.ي',currency_code='YER',
    timezone='Asia/Aden',dateformat='Y-m-d',timeformat='H:i:s',currency_decimals='0',
    quantity_decimals='3',tax_decimals='2',cash_decimals='0',country_codes='YE',
    payment_reference_code_min='3',payment_reference_code_max='40')
locale.pop('date_or_time_format',None)
h.json_ok(h.post('config/saveLocale',locale,locale_page),'quantity precision differs from whole-riyal currency')
item('TAX-WEIGHT',101,0);cid=customer('Weight');id=sale(cid,'TAX-WEIGHT','1.5',10,0)
h.check(balance(cid)==137,'fractional quantity invoice historical whole-riyal total')
weight_returns=[finish(id,start(id,'0.5'),D(x),D(0)) for x in [46,45,46]]
h.check(balance(cid)==0 and D(scalar(f'SELECT SUM(amount) FROM T_pos_linked_returns WHERE original_sale_id={id}'))==137,
        'fractional quantity returns release whole-riyal exact residual')
# report totals as per settlement; historical line amounts must survive changed tax configuration.
report=h.report(str(today),str(today))
from urllib.parse import urlencode
report=json.loads(h.request('sales/search?'+urlencode(dict(start_date=str(today),end_date=str(today),limit=100,offset=0,sort='sale_id',order='asc',search=''))))
rows={int(x['sale_id']):x for x in report['rows'] if str(x['sale_id']).isdigit()}
h.check(h.money(rows[ra]['amount_due'])==-amount and h.money(rows[rb]['amount_due'])==-(23-amount),'daily sales exact returned line totals')
# Actual standalone PDF of the first 189 return. Uses the same renderer as production.
import os,unicodedata
from tempfile import TemporaryDirectory
from subprocess import run
from playwright.sync_api import sync_playwright,expect
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
    page=browser.new_page(accept_downloads=True);page.set_default_timeout(20000)
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith((h.base+'/','blob:','data:')) else route.abort())
    page.goto(h.base+'/login');page.fill('#input-username','admin');page.fill('[name=password]','pointofsale');page.click('#submit-button');page.wait_for_url('**/home')
    page.goto(h.base+f'/sales/receipt/{r1}')
    link=page.locator('[data-receipt-download]');expect(link).to_have_attribute('href',re.compile(r'^blob:'))
    with TemporaryDirectory() as output:
        with page.expect_download() as event: link.click()
        pdf=Path(output)/'tax-return.pdf';event.value.save_as(str(pdf))
        raw=run(['pdftotext','-layout',str(pdf),'-'],check=True,capture_output=True).stdout.decode()
        text=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
        h.check('VAT-FIXTURE' in text and '189' in text and '180' in text and '9' in text,'real PDF shows historic net, tax and settlement',text)
    browser.close()
print('Historical discount and tax acceptance successful',flush=True)
