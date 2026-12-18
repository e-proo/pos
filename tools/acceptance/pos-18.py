#!/usr/bin/env python3
"""Synthetic inventory acceptance. Run only against a disposable local POS database."""
from pathlib import Path
from runpy import run_path

phase2 = run_path(str(Path(__file__).with_name('pos-phase2.py')))
globals().update({k: phase2[k] for k in ('db','check','request','post','json_ok','stock','cash','re','fdata','Decimal','sales_count')})

def complete_key(page, name):
    return re.search(fr'name="{name}" value="([0-9a-f]{{32}})"', page).group(1)

def policy(mode):
    p = request('config/inventoryPolicy')
    post('config/inventoryPolicy', {'mode': mode}, p)
    check(db("SELECT value FROM T_app_config WHERE `key`='inventory_sale_policy'")==[[mode]], 'policy set: '+mode)

def draft(barcode, qty, tender):
    p = post('sales/changeMode', {'mode':'sale'}, request('sales'))
    for _ in range(qty):
        p = post('sales/add', {'item':barcode}, p)
    return post('sales/addPayment', {'payment_type':cash,'amount_tendered':str(tender),'complete_after_payment':'0'}, p)

def receiving(barcode, price, units):
    p = request('receivings')
    p = post('receivings/add', {'item':barcode}, p)
    line = re.search(r'id="cart_(\d+)"', p).group(1)
    p = post('receivings/editItem/'+line, {
        'description':'','serialnumber':'','quantity':'1','price':str(price),'receiving_quantity':str(units),'discount':'0','discount_type':'0'
    }, p)
    fields = {'receiving_request_key':complete_key(p,'receiving_request_key'),'payment_type':cash}
    out = post('receivings/complete', fields, p)
    return out, fields

def main():
    phase2['go']()
    check(db("SELECT value FROM T_app_config WHERE `key`='inventory_sale_policy'")==[['warn']], 'fresh install retains historical warn behavior')
    barcode = '2000000000039'
    loc = db('SELECT location_id FROM T_stock_locations WHERE deleted=0')[0][0]
    item = json_ok(post('items/save', {
        'name':'TEST-P18-MILK','category':'TEST-P18','item_number':barcode,
        'description':'','tax_names[]':[''],'tax_percents[]':[''],'receiving_quantity':'30','qty_per_pack':'1',
        'unit_price':'200','cost_price':'150','reorder_level':'0','pack_name':'piece',f'quantity_{loc}':'0',
    }, request('items')), 'created stock-zero synthetic milk')
    item_id = int(item['id'])
    cost = lambda: Decimal(db(f'SELECT cost_price FROM T_items WHERE item_id={item_id}')[0][0])
    movement = lambda: db(f'SELECT COUNT(*) FROM T_inventory WHERE trans_items={item_id}')
    receipt_count = lambda: db('SELECT COUNT(*) FROM T_receivings')
    totals = lambda: [sales_count(), db('SELECT COUNT(*),SUM(payment_amount) FROM T_sales_payments'), movement(), stock()[barcode]]

    policy('block')
    p = draft(barcode, 5, 1000)
    fields = {'inventory_request_key':complete_key(p,'inventory_request_key')}
    initial = totals()
    denied = post('sales/complete', fields, p)
    check('يتجاوز رصيد الموقع' in denied and 'المتاح:' in denied and 'المطلوب:' in denied and totals()==initial, 'strict mode denied shortage without sale, payment or movement', re.findall(r'alert-danger[^>]*>([^<]+)', denied)[:1])

    policy('warn')
    sold = post('sales/complete', fields, denied)
    sale_id = sales_count()
    check(sale_id==initial[0]+1 and stock()[barcode]==-5 and cost()==150 and 'TEST-P18-MILK' in sold, 'warn mode completes same draft to -5')
    replay = post('sales/complete', fields, request('sales'))
    check('TEST-P18-MILK' in replay and sales_count()==sale_id and stock()[barcode]==-5, 'sale replay returns receipt and makes no additional deductions')

    conf = request('config')
    general = fdata(conf,'general_config_form')
    general['receiving_calculate_average_price'] = '1'
    json_ok(post('config/saveGeneral', general, conf), 'enabled weighted average for edge-case validation')
    out, fields = receiving(barcode, 180, 3)
    check('RECV ' in out and stock()[barcode]==-2 and cost()==150, 'partial receipt absorbs -5 to -2; holds cost')
    before = receipt_count()
    again = post('receivings/complete', fields, request('receivings'))
    check('RECV ' in again and receipt_count()==before and stock()[barcode]==-2, 'receipt replay does not duplicate stock or payment')
    out, _ = receiving(barcode, 180, 30)
    check('RECV ' in out and stock()[barcode]==28 and cost()==150, 'carton receipt multiplies pack quantity and crosses to +28 without changing cost')
    historical_cost = Decimal(db(f'SELECT item_cost_price FROM T_sales_items WHERE item_id={item_id} LIMIT 1')[0][0])
    check(historical_cost==150, 'receiving does not recalculate cost of already completed sales')

    policy('silent')
    check(db('SELECT COUNT(*) FROM T_inventory_policy_changes')==[['3']], 'settings record mode changes in audit history')
    print('POS-18 serial inventory acceptance complete', flush=True)

if __name__ == '__main__':
    main()
