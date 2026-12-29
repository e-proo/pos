#!/usr/bin/env python3
"""Phase 1 OSPOS runtime acceptance; only disposable, empty, localhost DB.
Requires OS POS server already migrated; POS_ACCEPTANCE_DATABASE matches SELECT DATABASE().
Uses Python standard library and the isolated MariaDB client wrapper for read-only assertions.
"""
import datetime as dt
import http.cookiejar
import json
import os
import re
import subprocess
import sys
from decimal import Decimal
from html import unescape
from html.parser import HTMLParser
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request
from zoneinfo import ZoneInfo

base = os.environ.get("POS_URL", "http://127.0.0.1:8099").rstrip("/")
db_cli = os.environ.get("POS_DB_CLI", "/tmp/pos-runtime/db")
schema = os.environ.get("POS_ACCEPTANCE_DATABASE", "")
prefix = os.environ.get("POS_DB_PREFIX", "ospos_")
cash = "نقدى"
cookie = http.cookiejar.CookieJar()
csrf_token = {}
class LocalRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        target = urlsplit(newurl)
        expected = urlsplit(base)
        if target.scheme != expected.scheme or target.hostname != expected.hostname or target.port not in (None, expected.port):
            raise AssertionError("refusing redirect outside local acceptance server")
        newurl = target._replace(netloc=expected.netloc).geturl()
        return super().redirect_request(req, fp, code, msg, headers, newurl)

http = build_opener(HTTPCookieProcessor(cookie), LocalRedirect())

def check(ok, label, evidence=None):
    print(("PASS " if ok else "FAIL ") + label + (" " + ascii(evidence) if evidence is not None else ""), flush=True)
    if not ok:
        raise AssertionError(label)

def db(q):
    return [x.split("\t") for x in subprocess.check_output([db_cli, "-N", "-B", "-e", q.replace("T_",prefix)], text=True).splitlines()]

class Form(HTMLParser):
    def __init__(self, html, target):
        super().__init__(convert_charrefs=True)
        self.target, self.active, self.found, self.fields = target, False, False, {}
        self.select = self.textarea = None
        self.feed(html)
    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        n = a.get("name")
        if tag == "form" and a.get("id") == self.target:
            self.active = self.found = True
        # Cart fields may be outside the form and associated through the form attribute.
        if a.get('form', self.target if self.active else '') != self.target:
            return
        if tag == "select":
            self.select = n if "disabled" not in a else None
        if tag == "option" and self.select:
            if "selected" in a or self.select not in self.fields:
                self.fields[self.select] = a.get("value","")
        if n and tag == "textarea" and "disabled" not in a:
            self.textarea = n
            self.fields[n] = ""
        if n and tag == "input" and "disabled" not in a and a.get("type") not in ("submit","button","file"):
            typ = a.get("type")
            if typ not in ("checkbox","radio") or "checked" in a:
                self.fields[n] = a.get("value", "on" if typ in ("checkbox","radio") else "")
    def handle_endtag(self, tag):
        if tag == "form":
            self.active = False
        if tag == "select":
            self.select = None
        if tag == "textarea":
            self.textarea = None
    def handle_data(self, data):
        if self.active and self.textarea:
            self.fields[self.textarea] += data

def request(path, data=None):
    request_headers = {"User-Agent": "OSPOS phase1 isolated acceptance"}
    if data is not None:
        request_headers["Content-Type"] = "application/x-www-form-urlencoded"
    url = base + "/" + path.lstrip("/")
    if urlsplit(url).hostname not in {"localhost","127.0.0.1"}:
        raise AssertionError("refusing non-loopback target")
    req = Request(url, data=None if data is None else urlencode(data,doseq=True).encode(), headers=request_headers)
    with http.open(req, timeout=30) as res:
        if urlsplit(res.geturl()).netloc != urlsplit(base).netloc:
            raise AssertionError("unexpected redirect")
        page = res.read().decode("utf-8")
        for name,value in re.findall(r"""name=["']([^"']*csrf[^"']*)["'][^>]*value=["']([^"']+)["']""", page, re.I):
            csrf_token[name] = value
        return page

def post(path, fields=None, page=None):
    fields = dict(fields or {})
    csrf = list(csrf_token.items())
    if not csrf and page:
        csrf = re.findall(r"""name=["']([^"']*csrf[^"']*)["'][^>]*value=["']([^"']+)["']""", page, re.I)
    fields.update(csrf)
    return request(path, fields)

def json_ok(html, label):
    r = json.loads(html)
    check(r.get("success") is True,label,r.get("message"))
    return r

def fdata(html,id):
    f=Form(html,id)
    check(f.found,"form "+id)
    return f.fields

def clean(html):
    return " ".join(unescape(re.sub(r"<[^>]+>", " ", html)).split())

def money(text):
    chars=re.sub(r"[^0-9.,-]", "",clean(text).replace("ر.ي",""))
    return Decimal(chars.replace(",",""))

def sales_count():
    return int(db("SELECT COUNT(*) FROM T_sales")[0][0])

def stock():
    return {r[0]:Decimal(r[1]) for r in db("SELECT i.item_number,q.quantity FROM T_items i JOIN T_item_quantities q USING(item_id) WHERE i.item_number LIKE '20000000000%'")}

def sale_rows():
    return db("SELECT sale_id,customer_id,sale_status,COALESCE(invoice_number,''),DATE(sale_time) FROM T_sales ORDER BY sale_id")

def paid(sale):
    return Decimal(db(f"SELECT COALESCE(SUM(payment_amount-cash_refund),0) FROM T_sales_payments WHERE sale_id={int(sale)}")[0][0])

def report(a,b):
    return json.loads(request("sales/search?"+urlencode({"start_date":a,"end_date":b,"limit":20,"offset":0,"sort":"sale_id","order":"asc","search":""})))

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
    json_ok(post("config/saveLocale",l,conf),"P1-01 saved Arabic + YER")
    conf=request("config")
    invoice=fdata(conf,"invoice_config_form")
    invoice["invoice_enable"]="1"
    json_ok(post("config/saveInvoice",invoice,conf),"enabled native invoice option")
    page=request("sales")
    check(re.search(r'<html[^>]+(?:lang=["\x27]ar\b|dir=["\x27]rtl)',page,re.I) or "المبيعات" in page,"P1-01 Arabic register wording")
    check(db("SELECT `key`,value FROM T_app_config WHERE `key` IN('currency_symbol','currency_code','language_code') ORDER BY `key`")==[["currency_code","YER"],["currency_symbol","ر.ي"],["language_code","ar-EG"]],"P1-01 currency and locale persisted")
    A,B,X="2000000000015","2000000000022","2000000000039"
    for name,barcode,qty,price,cost in [("TEST-P1-A",A,20,200,150),("TEST-P1-B",B,10,600,450)]:
        json_ok(post("items/save",{"name":name,"category":"TEST-P1","item_number":barcode,"description":"","tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,"unit_price":price,"cost_price":cost,"reorder_level":0,"pack_name":"piece" if name.endswith("A") else "pack",f"quantity_{loc}":qty},page),"synthetic item "+name)
    check(stock()=={A:20,B:10},"initial stock",stock())
    user=json_ok(post("customers/save",{"first_name":"TEST-P1","last_name":"Customer","email":"","phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"","tax_id":"","account_number":"","company_name":"","discount":"","package_id":"","sales_tax_code_id":"","date":dt.datetime.now(ZoneInfo("Asia/Aden")).strftime("%Y-%m-%d %H:%M:%S"),"employee_id":1},page),"synthetic customer")
    cust=int(user["id"])
    page=post("sales/changeMode",{"mode":"sale"},page)
    for barcode in [A,A,B]:
        page=post("sales/add",{"item":barcode},page)
    check("TEST-P1-A" in page and "TEST-P1-B" in page,"P1-02/P1-08 keyboard-entry scan simulation selects both SKUs")
    held=stock()
    unknown=post("sales/add",{"item":X},page)
    check(stock()==held and sales_count()==0 and "غير قادر على إضافة صنف" in unknown and unknown.count("TEST-P1-A")==page.count("TEST-P1-A") and unknown.count("TEST-P1-B")==page.count("TEST-P1-B"),"P1-03 unknown barcode leaves sale and stock unchanged")
    page=post("sales/addPayment",{"payment_type":cash,"amount_tendered":"1000","complete_after_payment":0},unknown)
    receipt=post("sales/complete",{},page)
    check(sales_count()==1,"P1-02 cash sale committed once")
    row=sale_rows()[0]
    cash_id=int(row[0])
    check("TEST-P1-A" in receipt and "TEST-P1-B" in receipt and ("1,000" in receipt or "1000" in receipt) and "ر.ي" in receipt,"P1-01/P1-02 displayed receipt items, amount and YER symbol")
    check(paid(cash_id)==1000 and stock()=={A:18,B:9},"P1-02 actual cash and stock",{"sale":cash_id,"payments":str(paid(cash_id)),"stock":stock()})
    page=post("sales/selectCustomer",{"customer":cust},request("sales"))
    for _ in range(3):
        page=post("sales/add",{"item":A},page)
    refused=post("sales/complete",{},page)
    check(sales_count()==1 and stock()=={A:18,B:9} and "المدفوعات لا تغطي المبلغ المستحق" in refused,"P1-04 normal checkout refuses unpaid sale")
    page=post("sales/changeMode",{"mode":"sale_invoice"},refused)
    result=post("sales/complete",{},page)
    check(sales_count()==2 and stock()=={A:15,B:9},"P1-05 completed unpaid invoice deducts inventory once")
    rid,rcust,status,number,original=sale_rows()[-1]
    check(int(rcust)==cust and status=="0" and bool(number) and paid(rid)==0 and stock()=={A:15,B:9},"P1-05 unpaid invoice linked, no cash",{"sale":rid,"status":status,"number":number,"receipt_items":("TEST-P1-A" in result)})
    edit=request("sales/edit/"+rid)
    edit_data=fdata(edit,"sales_edit_form")
    check("payment_amount_new" in edit_data and money(edit_data["payment_amount_new"])==600,"P1-05 invoice edit shows 600 due")
    # Date separation fixture only: set past sale date through native edit BEFORE collection.
    # The payment POST below preserves that date exactly.
    earlier=(dt.date.fromisoformat(original)-dt.timedelta(days=1)).isoformat()
    t=edit_data["date"].split(" ",1)[1]
    edit_data.update({"date":earlier+" "+t,"payment_type_new":"--","payment_amount_new":""})
    json_ok(post("sales/save/"+rid,edit_data,edit),"fixture: date the synthetic invoice one day earlier before receipt")
    edit=request("sales/edit/"+rid)
    e=fdata(edit,"sales_edit_form")
    check(e["date"].startswith(earlier),"fixture: invoice date separated from collection date")
    e.update({"payment_type_new":cash,"payment_amount_new":"250"})
    json_ok(post("sales/save/"+rid,e,edit),"P1-06 new 250 payment on same invoice")
    after=fdata(request("sales/edit/"+rid),"sales_edit_form")
    check(money(after["payment_amount_new"])==350 and paid(rid)==250 and sales_count()==2 and stock()=={A:15,B:9} and sale_rows()[-1][-1]==earlier,"P1-06 balance 350, no duplicate sale/deduction; invoice date preserved")
    combined=report(earlier,original)
    amounts=combined["rows"][-1]
    check(int(combined["total"])==2 and money(amounts["amount_due"])==1600 and money(amounts["amount_tendered"])==1250 and money(amounts["change_due"])==-350,"P1-07 overall sales/cash/due in actual reports",amounts)
    old=report(earlier,earlier)
    today=report(original,original)
    dates=db(f"SELECT DATE(payment_time),SUM(payment_amount-cash_refund) FROM T_sales_payments WHERE sale_id={int(rid)} GROUP BY DATE(payment_time)")
    fmt=lambda h: money(re.findall(r'<div class="summary_row">([^<]+)</div>',h)[-1])
    check(len(dates)==1 and dates[0][0]==original and Decimal(dates[0][1])==250 and fmt(old["payment_summary"])==250 and fmt(today["payment_summary"])==1000,
          "P1-07 reproduced native accounting gap: payment row recorded on collection day, report books the 250 on prior invoice date",
          {"invoice_date":earlier, "collection_date":original,"report_invoice_date":clean(old["payment_summary"]),"report_collection_date":clean(today["payment_summary"])})
    customer_report = request(f"reports/specific_customers/{earlier}/{original}/{cust}/complete/all")
    check("TEST-P1-A" in customer_report and "TEST-P1-B" not in customer_report and f"sales/edit/{rid}" in customer_report.replace(chr(92)+"/","/"),
          "P1-07 customer-specific actual report shows only the linked invoice; it is not a debt ledger")
    print("OBSERVED P1-07: invoice edit tracks its balance; test customer-level independent ledger/statement separately, not equivalent to invoice arithmetic.",flush=True)
    print("PENDING P1-08: physical scanner and device output not exercised by numeric HTTP input.",flush=True)

if __name__ == "__main__":
    try:
        go()
    except Exception as exc:
        print("STOP:",type(exc).__name__,str(exc),file=sys.stderr,flush=True)
        raise

