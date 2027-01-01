"""Root integration: package prices across FX review and actual register sale."""
import os,json,re
from pathlib import Path
from runpy import run_path
from decimal import Decimal as D
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect
ROOT=Path(__file__).resolve().parents[2]
h=run_path(str(ROOT/'tools/acceptance/pos-phase1.py'))
base,schema,db,request,post,check,fdata,ok=(h[k] for k in ('base','schema','db','request','post','check','fdata','json_ok'))
assert schema.startswith('pos_units_') and h['urlsplit'](base).hostname=='127.0.0.1' and db('SELECT DATABASE()')==[[schema]]
post('login',{'username':'admin','password':'pointofsale'},request('login'))
loc=int(db('SELECT MIN(location_id) FROM T_stock_locations WHERE deleted=0')[0][0])
suffix=uuid4().hex[:10]; sku='INTEG-'+suffix
def rate(v):
 page=request('purchase-fx'); d=fdata(page,'purchase-fx-form'); d.update(currency='SAR',rate=v,source_reference='INTEG-FX-'+suffix+'-'+v);post('purchase-fx/record',d,page)
rate('450')
post('fx-retail/settings',{'step':'10','enabled':'1'},request('fx-retail'))
units={'base_code':'piece','revision':0,'purchase_key':'u1','units':[{'key':'u1','label':'كرتون','factor':'10','sale_price':'3800','barcode':sku+'-C'},{'key':'u2','label':'باكيت','factor':'5','sale_price':None,'barcode':sku+'-P'}]}
f={'name':'تكامل عبوات '+suffix,'category':'','item_number':sku,'description':'','unit_price':'400','cost_price':'300','tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'1','qty_per_pack':'1','pack_name':'piece','reorder_level':'0',f'quantity_{loc}':'100','unit_profile_json':json.dumps(units,ensure_ascii=False),'fx_card_cost':'0.7','fx_card_currency':'SAR','fx_card_revision':'0'}
cid=int(ok(post('items/save',f,request('items/view')),'create item with package and foreign source')['id'])
stock=lambda: D(db(f'SELECT quantity FROM T_item_quantities WHERE item_id={cid} AND location_id={loc}')[0][0])
price=lambda: D(db(f'SELECT unit_price FROM T_items WHERE item_id={cid}')[0][0])
assert stock()==100 and price()==400
# Actual register distinct price and quantity for scanning; no checkout needed for first proof.
def new_session():
 s=run_path(str(ROOT/'tools/acceptance/pos-phase1.py'));s['post']('login',{'username':'admin','password':'pointofsale'},s['request']('login'));return s
def cart(s,barcode):
 return s['post']('sales/add',{'item':barcode},s['request']('sales'))
def current_cart_price(page):
 # price field is canonical on register item edit form; use the line with exact barcode text.
 line=re.search(r'id="cart_(\d+)"',page)
 if not line: raise AssertionError('no register line')
 return D(fdata(page,'cart_'+line[1])['price'].replace(',',''))
old=new_session()
oldpage=cart(old,sku+'-C')
assert current_cart_price(oldpage)==3800, current_cart_price(oldpage)
rate('500')
assert price()==400, 'FX rate by itself must not publish base price'
p=post('fx-retail/preview',{'items[]':[cid]},request('fx-retail'))
assert '450 YER' in p and '350 YER' in p,p[:500]
assert price()==400
form=fdata(p,'fx-approve-form');form[f'choice[{cid}]']='safe';post('fx-retail/approve',form,p)
assert price()==450,price()
assert stock()==100
# An already-open cash register keeps its old amount until the cashier reviews it.
pending=old['request']('sales')
assert 'fx-sale-review-form' in pending
review=fdata(pending,'fx-sale-review-form')
accepted=old['post']('sales/reviewRetailPrices',review,pending)
assert 'fx-sale-review-form' not in accepted
assert current_cart_price(accepted)==4275
fresh=new_session()
freshpage=cart(fresh,sku+'-C')
assert current_cart_price(freshpage)==4275,current_cart_price(freshpage)
auto=new_session(); autopage=cart(auto,sku+'-P'); assert current_cart_price(autopage)==2250,current_cart_price(autopage)
piece=new_session(); piecepage=cart(piece,sku);assert current_cart_price(piecepage)==450,current_cart_price(piecepage)
print('PASS stale draft reviewed explicitly; original package 3800, no repricing until explicit approval, then 4275 / automatic 2250 / base 450; stock unchanged by price revision')
# New item report is exercised by the companion report tests; browse actual register on 390/1280.
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ['POS_CHROMIUM_EXECUTABLE'],args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage'])
 for w in (390,1280):
  c=b.new_context(viewport={'width':w,'height':900})
  page=c.new_page();page.set_default_timeout(15000)
  page.goto(base+'/login');page.locator('#input-username').fill('admin');page.locator('[name=password]').fill('pointofsale');page.locator('#submit-button').click();page.wait_for_url('**/home')
  page.goto(base+'/sales')
  item=page.locator('#item');page.wait_for_function("() => !!window.jQuery && !!jQuery('#item').data('ui-autocomplete')")
  item.fill(sku+'-C');item.press('Enter')
  line=page.locator('#cart_contents .pos-sale-line').filter(has_text='تكامل عبوات '+suffix)
  expect(line).to_have_count(1)
  assert '4275' in line.inner_text().replace(',',''),line.inner_text()
  print('PASS barcode UI',w)
  c.close()
 b.close()

# Finish an actual sale at the approved package price and reconcile its base quantity.
drawer_name='INTEG drawer '+suffix
post('cash_drawers/configure',{'name':drawer_name,'sale_default':'1','withdraw_default':'1'},request('cash_drawers'))
drawer=int(db(f"SELECT id FROM T_pos_cash_drawers WHERE name='{drawer_name}'")[0][0])
post('cash_drawers/open',{'drawer_id':drawer,'opening_cash':'10000'},request('cash_drawers'))
form=fdata(accepted,'buttons_form')
form.update(checkout_amount='4275',checkout_method='cash',checkout_intent='pay')
receipt=old['post']('sales/complete',form,accepted)
sale_rows=db(f'SELECT sale_id,unit_key,base_quantity,item_unit_price FROM T_sales_items WHERE item_id={cid}')
assert len(sale_rows)==1 and sale_rows[0][1:]==['u1','10.000','4275.00'],sale_rows
assert db(f'SELECT a.unit_price_base FROM T_pos_sale_unit_price_anchors a JOIN T_sales_items s USING(sale_id,item_id,line) WHERE s.item_id={cid}')==[['400.00']]
assert db(f"SELECT sale_price_base FROM T_pos_item_unit_price_anchors WHERE item_id={cid} AND unit_key='u1'")==[['400.00']]
assert stock()==90,stock()
print('PASS completed sale persisted exact package price and deducted ten base pieces')
