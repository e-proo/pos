#!/usr/bin/env python3
# Synthetic runtime acceptance, only a freshly migrated disposable local database.
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

globals().update({k: v for k, v in run_path(str(Path(__file__).with_name('pos-phase1.py'))).items() if not k.startswith('__')})

def go():
    check(urlsplit(base).scheme=="http" and urlsplit(base).hostname in {"127.0.0.1","localhost"} and bool(re.fullmatch(r"[a-zA-Z0-9_]+",prefix)),"isolation: loopback and valid prefix")
    check(bool(re.fullmatch(r"(?:pos[_a-z0-9]*|ospos[_a-z0-9]*)(?:test|p1|acceptance)[_a-z0-9]*",schema,re.I)) and db("SELECT DATABASE()")==[[schema]],"isolation: exact explicitly named disposable test database")
    check(db("SELECT (SELECT COUNT(*) FROM T_sales),(SELECT COUNT(*) FROM T_items),(SELECT COUNT(*) FROM T_customers)")==[["0","0","0"]],"isolation: zero existing sales, items or customers")
    check(db("SELECT COUNT(*) FROM T_stock_locations WHERE deleted=0")==[["1"]],"one stock location")
    loc=int(db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0])
    login=request("login")
    authed=post("login",{"username":os.environ.get("POS_TEST_USERNAME","admin"), "password":os.environ.get("POS_TEST_PASSWORD","pointofsale")},login)
    check("login-form" not in authed,"authenticated stock application")
    conf=request("config")
    l=fdata(conf,"locale_config_form")
    l.update({"language":"ar-EG:arabic","number_locale":"en_US","currency_symbol":"ر.ي","currency_code":"YER","timezone":"Asia/Aden","dateformat":"Y-m-d","timeformat":"H:i:s","currency_decimals":"0","tax_decimals":"2","quantity_decimals":"0","cash_decimals":"0","country_codes":"YE","payment_reference_code_min":"3","payment_reference_code_max":"40"})
    l.pop("date_or_time_format",None)
    json_ok(post("config/saveLocale",l,conf),"fixture saved Arabic + YER")
    conf=request("config")
    invoice=fdata(conf,"invoice_config_form")
    invoice["invoice_enable"]="1"
    json_ok(post("config/saveInvoice",invoice,conf),"enabled native invoice option")
    page=request("sales")
    check(re.search(r'<html[^>]+(?:lang=["\x27]ar\b|dir=["\x27]rtl)',page,re.I) or "المبيعات" in page,"fixture Arabic register wording")
    check(db("SELECT `key`,value FROM T_app_config WHERE `key` IN('currency_symbol','currency_code','language_code') ORDER BY `key`")==[["currency_code","YER"],["currency_symbol","ر.ي"],["language_code","ar-EG"]],"fixture currency and locale persisted")
    A,B,X="2000000000015","2000000000022","2000000000039"
    for name,barcode,qty,price,cost in [("TEST-P1-A",A,20,200,150),("TEST-P1-B",B,10,600,450)]:
        json_ok(post("items/save",{"name":name,"category":"TEST-P1","item_number":barcode,"description":"","tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,"unit_price":price,"cost_price":cost,"reorder_level":0,"pack_name":"piece" if name.endswith("A") else "pack",f"quantity_{loc}":qty},page),"synthetic item "+name)
    check(stock()=={A:20,B:10},"initial stock",stock())
    user=json_ok(post("customers/save",{"first_name":"TEST-P1","last_name":"Customer","email":"","phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"","tax_id":"","account_number":"","company_name":"","discount":"","package_id":"","sales_tax_code_id":"","date":dt.datetime.now(ZoneInfo("Asia/Aden")).strftime("%Y-%m-%d %H:%M:%S"),"employee_id":1},page),"synthetic customer")
    cust=int(user["id"])

    statement=lambda: json.loads(request(f'customers/statement/{cust}?format=json'))
    check(statement()['outstanding']=='0.00' and statement()['invoices']==[], 'POS-3 new customer starts at zero')
    page=post('sales/changeMode',{'mode':'sale_invoice'},page)
    for barcode in [A,A,B]:
        page=post('sales/add',{'item':barcode},page)
    refused=post('sales/complete',{},page)
    check('اختر عميلاً' in refused and sales_count()==0 and stock()=={A:20,B:10}, 'POS-3 unpaid invoice without customer rejected, no sale or stock write')
    page=post('sales/selectCustomer',{'customer':cust},refused)
    page=post('sales/addPayment',{'payment_type':cash,'amount_tendered':'400','complete_after_payment':0},page)
    post('sales/setInvoiceNumber',{'sales_invoice_number':'81201'},page)
    page=request('sales')
    receipt=post('sales/complete',{},page)
    check(sales_count()==1 and paid(1)==400 and stock()=={A:18,B:9}, 'POS-3 mixed sale 1000, cash 400, stock 18 and 9')
    check('TEST-P1-A' in receipt and 'TEST-P1-B' in receipt, 'POS-3 real invoice response')
    result=statement()
    html=request(f'customers/statement/{cust}')
    check(result['outstanding']=='600.00' and len(result['invoices'])==1 and result['invoices'][0]['remaining']=='600.00' and 'الأرصدة المستحقة' in html and '81201' in html,
          'POS-3 actual statement contains invoice once, balance 600',result['invoices'])
    post('sales/complete',{},request('sales'))
    check(sales_count()==1 and statement()['outstanding']=='600.00', 'POS-3 replay on cleared register did not create second invoice')
    for action in ['save','delete']:
        try:
            post(f'sales/{action}/1',{},request('sales'))
            raise AssertionError('legacy accounting mutation unexpectedly succeeded')
        except HTTPError as e:
            check(e.code==409,f'POS-3 native {action} cannot mutate tracked sale')
    check(sales_count()==1 and paid(1)==400 and stock()=={A:18,B:9},'POS-3 recorded tender and stock stay unchanged after denied mutations')
    backdate=os.environ.get('POS_FIXTURE_YESTERDAY')
    if backdate:
        subprocess.run([backdate,'1'],check=True)
    sold=sale_rows()[0][-1]
    payment_page=request('collections/collect/1')
    key_from=lambda page: re.search(r'name="request_key" value="([^"]+)"',page).group(1)
    key=key_from(payment_page)
    first=post('collections/collect/1',{'request_key':key,'amount':'250'},payment_page)
    today=db('SELECT DATE(received_at) FROM T_customer_collection_receipts WHERE receipt_id=1')[0][0]
    check('250.00' in first and '350.00' in first and '81201' in first and today in first and '#1' in first,
          'POS-4 first receipt has number, original invoice, timestamp, amount and 350 balance')
    check(statement()['outstanding']=='350.00' and sales_count()==1 and paid(1)==650,
          'POS-4 250 collected against existing sale, no second sale')
    replay=post('collections/collect/1',{'request_key':key,'amount':'250'},first)
    check('#1' in replay and db('SELECT COUNT(*) FROM T_customer_collection_receipts')==[['1']] and paid(1)==650,
          'POS-4 replay returns same receipt without taking another payment')
    payment_page=request('collections/collect/1')
    key=key_from(payment_page)
    try:
        post('collections/collect/1',{'request_key':key,'amount':'351'},payment_page)
        raise AssertionError('overpayment accepted')
    except HTTPError as e:
        check(e.code==409,'POS-4 overpayment refused')
    payment_page=request('collections/collect/1')
    second=post('collections/collect/1',{'request_key':key_from(payment_page),'amount':'350'},payment_page)
    check('#2' in second and '0.00' in second and statement()['outstanding']=='0.00'
          and sales_count()==1 and paid(1)==1000 and stock()=={A:18,B:9},
          'POS-4 second distinct receipt closes balance; no new sale or stock change')
    fmt=lambda h: money(re.findall(r'<div class="summary_row">([^<]+)</div>',h)[-1])
    if backdate:
        check(sold<today and fmt(report(sold,sold)['payment_summary'])==400
              and fmt(report(today,today)['payment_summary'])==600,
              'POS-4 Daily Sales actual cash: 400 on sale day, 600 on collection day')

    def sale(mode, qty, number=None, tender=None):
        p=post('sales/changeMode',{'mode':mode},request('sales'))
        p=post('sales/selectCustomer',{'customer':cust},p)
        for _ in range(qty):
            p=post('sales/add',{'item':A},p)
        if number:
            post('sales/setInvoiceNumber',{'sales_invoice_number':number},p)
        if tender:
            p=post('sales/addPayment',{'payment_type':cash,'amount_tendered':str(tender),'complete_after_payment':0},p)
        return post('sales/complete',{},p)

    def return_one(sale_id, qty='-1'):
        p=post('sales/changeMode',{'mode':'return'},request('sales'))
        p=post('sales/add',{'item':f'POS {sale_id}'},p)
        match=re.search(r'id="cart_(\d+)"',p)
        if not match: return p
        line=match.group(1)
        fields=fdata(p,f'cart_{line}')
        fields.update(quantity=qty,discount_type=0,discounted_total='')
        p=post(f'sales/editItem/{line}',fields,p)
        return_fields=fdata(p,'buttons_form')
        if 'return_channel' in return_fields or 'id="return-channel"' in p:
            return_fields.update(return_channel='cash',return_confirmed='1',return_reference='')
        return post('sales/complete',return_fields,p)

    sale('sale_invoice',3,'81202')
    debt_id=int(sale_rows()[-1][0])
    check(sales_count()==2 and paid(debt_id)==0 and stock()=={A:15,B:9}
          and statement()['outstanding']=='600.00','POS-5 separate 600 unpaid invoice')
    if grant_fixture := os.environ.get('POS_FIXTURE_RETURN_GRANT'):
        subprocess.run([grant_fixture,'deny'],check=True)
        try:
            return_one(debt_id)
            check(sales_count()==2 and stock()=={A:15,B:9} and statement()['outstanding']=='600.00',
                  'POS-5 user without reversal grant cannot change debt, sale or stock')
        finally:
            subprocess.run([grant_fixture,'allow'],check=True)
    ret=return_one(debt_id)
    debug=os.environ.get('POS_TEST_DEBUG_HTML')
    if debug:
        Path(debug).write_text(ret)
    ret_id=int(sale_rows()[-1][0])
    check(sales_count()==3 and db(f'SELECT original_sale_id,kind,amount FROM T_pos_linked_returns WHERE return_sale_id={ret_id}')
          ==[[str(debt_id),'debt_credit','200.00']] and statement()['outstanding']=='400.00'
          and paid(ret_id)==0 and stock()=={A:16,B:9},
          'POS-5 linked unpaid return: stock +1, debt 600→400, no cash movement')
    check(f'POS {debt_id}' in request(f'sales/receipt/{ret_id}'), 'POS-5 printable return refers to original receipt')
    return_one(debt_id,'-3')
    check(sales_count()==3 and stock()=={A:16,B:9} and statement()['outstanding']=='400.00',
          'POS-5 return above original quantity refused')
    post('sales/cancel',{},request('sales'))
    sale('sale',1,tender=200)
    cash_id=int(sale_rows()[-1][0])
    check(sales_count()==4 and paid(cash_id)==200 and stock()=={A:15,B:9}, 'POS-5 prepared fully paid cash sale')
    return_one(cash_id)
    refund_id=int(sale_rows()[-1][0])
    check(sales_count()==5 and paid(refund_id)==-200 and stock()=={A:16,B:9}
          and statement()['outstanding']=='400.00' and db(f'SELECT original_sale_id,kind,amount FROM T_pos_linked_returns WHERE return_sale_id={refund_id}')
          ==[[str(cash_id),'cash_refund','200.00']],
          'POS-5 linked paid return refunds 200 cash, restores unit and does not create customer debt')
    daily_rows = {int(row['sale_id']): row for row in report(today, today)['rows']}
    debt = daily_rows[debt_id]
    check(debt['operation_type']=='بيع آجل بالكامل' and money(debt['amount_due'])==600
          and money(debt['paid_amount'])==0 and money(debt['remaining_amount'])==400,
          'Daily Sales shows debt-reducing return without counting it as a payment')
    refund = daily_rows[refund_id]
    check(refund['operation_type']=='مرتجع' and money(refund['amount_due'])==-200
          and money(refund['paid_amount'])==-200 and money(refund['remaining_amount'])==0,
          'Daily Sales keeps a cash refund negative and separate from customer debt')
    print('Phase 2 runtime acceptance complete',flush=True)

if __name__ == '__main__':
    go()
