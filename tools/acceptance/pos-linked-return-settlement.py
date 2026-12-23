#!/usr/bin/env python3
"""Split linked return acceptance, synthetic loopback database only."""
import datetime as dt
import json
import re
from decimal import Decimal as D
from pathlib import Path
from runpy import run_path
from zoneinfo import ZoneInfo
from urllib.error import HTTPError

f = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, act, scalar, total, collect = (f[k] for k in ('h','act','scalar','total','collect'))
fixture = f['fixture']
drawer = f['drawer']
today = dt.datetime.now(ZoneInfo('Asia/Aden')).date()
closed = h.db('SELECT * FROM T_pos_cash_shifts WHERE closed_at IS NOT NULL ORDER BY id')
act('open', {'drawer_id':drawer, 'opening_cash':'10000'})
shift = int(scalar(f'SELECT id FROM T_pos_cash_shifts WHERE open_drawer_id={drawer}'))
sku = ('RET-ALPHA','RET-BETA')
for index, barcode in enumerate(sku):
    h.json_ok(h.post('items/save', {
        'name': 'مرتجع تجريبي ' + ('حليب' if index == 0 else 'زيت'),
        'item_number': barcode, 'category':'ReturnFixture', 'description':'', 'unit_price':'100',
        'cost_price':str(60+index*10), 'tax_names[]':[''], 'tax_percents[]':[''],
        'receiving_quantity':'1', 'qty_per_pack':'1','pack_name':'piece','reorder_level':'0',
        f"quantity_{fixture['loc']}":100,
    }, h.request('items')), 'isolated return item '+barcode)

def debt_customer(label):
    fields = dict(f['customer_fields'], first_name='RET'+label, last_name='Synthetic')
    return int(h.json_ok(h.post('customers/save', fields, h.request('customers')), 'new synthetic customer '+label)['id'])

def sale(label, paid='0'):
    customer = debt_customer(label)
    page = h.post('sales/changeMode', {'mode':'sale'}, h.request('sales'))
    page = h.post('sales/selectCustomer', {'customer':customer}, page)
    for barcode in sku:
        for _ in range(5):
            page = h.post('sales/add', {'item':barcode}, page)
    form = h.fdata(page, 'buttons_form')
    form.update(checkout_amount=paid, checkout_method='cash', checkout_intent='credit')
    done = h.post('sales/complete', form, page)
    h.check('receipt_wrapper_58' in done, '1,000 two-item invoice created')
    id = int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={customer}'))
    return customer,id

def start_return(id, qty, second=False):
    page = h.post('sales/changeMode', {'mode':'return'}, h.request('sales'))
    page = h.post('sales/add', {'item':f'POS {id}'}, page)
    lines = re.findall(r'id="cart_(\d+)"',page)
    h.check(len(lines) == 2, 'original two source lines selectable', lines)
    if qty == 10: return page
    keep = lines[1] if second else lines[0]
    discard = lines[0] if second else lines[1]
    page = h.post(f'sales/deleteItem/{discard}', {}, page)
    fields = h.fdata(page, f'cart_{keep}')
    fields.update(quantity=str(qty), discount_type=0, discounted_total='')
    return h.post(f'sales/editItem/{keep}', fields, page)

def settlement(page, expected_debt, expected_refund, expected_remaining, channel='', reference=''):
    for name,value in [('credit',expected_debt), ('refund',expected_refund), ('remaining',expected_remaining)]:
        matches = re.findall(r'data-return-'+name+r'="([\d.]+)"',page)
        h.check(matches and D(matches[0]) == D(value), f'review {name} = {value}',matches)
    fields = h.fdata(page, 'buttons_form')
    if channel: fields.update(return_channel=channel, return_reference=reference, return_confirmed='1')
    return fields

def snapshot():
    return h.db('CHECKSUM TABLE T_sales,T_sales_items,T_sales_payments,T_pos_linked_returns,'
                'T_pos_linked_return_lines,T_customer_return_credits,T_customer_collection_receipts,T_pos_cash_movements,T_inventory,T_item_quantities')

def stock():
    return {k:D(v) for k,v in h.db("SELECT i.item_number, SUM(q.quantity) FROM T_items i JOIN T_item_quantities q USING(item_id) WHERE i.item_number IN ('RET-ALPHA','RET-BETA') GROUP BY i.item_number")}

def debt(customer):
    return D(json.loads(h.request(f'customers/statement/{customer}?format=json'))['outstanding'])

def original_data(id):
    return (h.db(f'SELECT * FROM T_sales WHERE sale_id={id}'), h.db(f'SELECT * FROM T_sales_items WHERE sale_id={id} ORDER BY line'),
            h.db(f'SELECT * FROM T_sales_payments WHERE sale_id={id} ORDER BY payment_id'),
            h.db(f'SELECT * FROM T_customer_collection_receipts WHERE sale_id={id} ORDER BY receipt_id'))

returns = []
for amount,credit,refund,balance,method,second in [
    (200,200,0,200,'',False),
    (400,400,0,0,'',False),
    (500,400,100,0,'bank',True),
    (1000,400,600,0,'cash',False),
]:
    customer,id = sale(str(amount))
    collect(f'collections/collect/{id}',600,'cash')
    h.check(debt(customer)==400, '600 collection leaves 400')
    saved=original_data(id)
    # Catalog correction must never alter the historical cost locked into return.
    h.db("UPDATE T_items SET cost_price=999 WHERE item_number IN ('RET-ALPHA','RET-BETA')")
    before_stock=stock()
    cash,bank = total(shift,'cash'),total(shift,'bank')
    page = start_return(id, amount//100, second)
    ref='RETURN-BANK-500' if method=='bank' else ''
    fields=settlement(page,credit,refund,balance,method,ref)
    if refund:
        before=snapshot()
        # Confirmation is essential; a client cannot provide a forged review.
        h.post('sales/complete',dict(fields,return_confirmed='0'),page)
        h.check(snapshot()==before,'no return without verified refund confirmation')
        h.post('sales/complete',dict(fields,return_review='0'*64),h.request('sales'))
        h.check(snapshot()==before,'tampered settlement review rejected')
        if method=='bank':
            h.post('office/payment-methods', {'bank':'0','check':'1'}, h.request('office/payment-methods'))
            h.post('sales/complete',fields,h.request('sales'))
            h.check(snapshot()==before,'disabled refund method rejected')
            h.post('office/payment-methods', {'bank':'1','check':'1'}, h.request('office/payment-methods'))
    response=h.post('sales/complete',fields,h.request('sales'))
    ret=int(scalar(f'SELECT MAX(sale_id) FROM T_sales WHERE customer_id={customer}'))
    h.check(ret!=id and f'POS {id}' in response, 'posted receipt references original')
    returns.append(ret)
    row=h.db(f'''SELECT r.amount, COALESCE(c.amount,0), r.refund_channel, r.refund_reference
        FROM T_pos_linked_returns r LEFT JOIN T_customer_return_credits c USING(return_sale_id) WHERE r.return_sale_id={ret}''')[0]
    h.check(D(row[0])==amount and D(row[1])==credit and row[2]==(method or 'NULL') and row[3]==(ref or 'NULL'), 'stored return split and method',row)
    h.check(h.paid(ret)==-refund and debt(customer)==balance and original_data(id)==saved,'original sale and collections immutable; balance/actual refund match')
    stock_after=stock()
    h.check(sum(stock_after[k]-before_stock[k] for k in sku)==amount//100
            and (amount==1000 or stock_after[sku[0 if second else 1]]==before_stock[sku[0 if second else 1]]),
            'exact returned stock restored to selected original source lines')
    historical=h.db(f'SELECT item_cost_price FROM T_sales_items WHERE sale_id={ret} ORDER BY item_id')
    h.check([D(r[0]) for r in historical]==([60,70] if amount==1000 else [70 if second else 60]),'original cost unaffected by catalog changes',historical)
    h.check(total(shift,'cash')==cash-(refund if method=='cash' else 0) and total(shift,'bank')==bank-(refund if method=='bank' else 0),
            'current shift posts real medium only, debt reduction no cash effect')
    h.check(h.db(f"SELECT COUNT(*) FROM T_pos_cash_movements WHERE source_id={ret} AND kind='return'") == [[str(1+(refund>0))]],
            'one debt movement and optional real refund')
    matches=h.db(f'SELECT COUNT(*) FROM T_pos_linked_return_lines WHERE return_sale_id={ret}')
    h.check(matches==[['2' if amount==1000 else '1']], 'per-original-line allocations persisted')
    export=json.loads(h.request(f'customers/statementPrint/{customer}?tab=purchases&view=documents&kind=returns&format=pdf-data&scope=report'))
    entry=dict(zip(export['report']['fields'],export['report']['rows'][0]))
    h.check(h.money(entry['return_total'])==amount and h.money(entry['debt_credit'])==credit and h.money(entry['cash_refunded'])==refund
            and (method!='bank' or ref==entry['refund_reference']), 'customer return report and standalone PDF data reconcile',entry)
    before=snapshot()
    replay=h.post('sales/complete',fields)
    h.check(f'POS {ret}' in replay and snapshot()==before,'exact replay returns original committed receipt only')
    if amount==1000:
        page=h.post('sales/changeMode', {'mode':'return'},h.request('sales'))
        page=h.post('sales/add',{'item':f'POS {id}'},page)
        h.check('id="finish_sale_button"' not in page and 'name="return_review"' not in page, 'fully returned invoice cannot refund again')
        h.post('sales/cancel',{},page)
    h.db("UPDATE T_items SET cost_price=CASE item_number WHEN 'RET-ALPHA' THEN 60 ELSE 70 END WHERE item_number IN ('RET-ALPHA','RET-BETA')")

# Another payment after the preview must invalidate the old reviewed settlement.
customer,id=sale('STALE')
collect(f'collections/collect/{id}',600,'cash')
page=start_return(id,5)
old=settlement(page,400,100,0,'cash')
collect(f'collections/collect/{id}',100,'cash')
before=snapshot()
h.post('sales/complete',old,h.request('sales'))
h.check(snapshot()==before and debt(customer)==300, 'real later collection invalidates stale reviewed return, no partial posting')
page=h.request('sales')
settlement(page,300,200,0,'cash')
h.post('sales/cancel',{},page)

# The cashier without reversal grant may not preview/complete a return.
fixture['switch']('cashier_a')
before=snapshot()
page=h.post('sales/changeMode',{'mode':'return'},h.request('sales'))
page=h.post('sales/add',{'item':f'POS {id}'},page)
h.check('name="return_review"' not in page, 'no authorized preview for unprivileged cashier')
h.post('sales/complete',old,page)
h.check(snapshot()==before,'unprivileged cashier cannot post return')
fixture['switch']('admin')
h.check(h.db('SELECT * FROM T_pos_cash_shifts WHERE closed_at IS NOT NULL ORDER BY id')==closed,'closed shift records untouched')
print('Linked return settlements: all checks completed.',flush=True)
