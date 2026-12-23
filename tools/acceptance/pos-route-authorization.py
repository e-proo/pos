#!/usr/bin/env python3
"""HTTP permission matrix on a newly migrated, disposable loopback POS DB."""
import http.cookiejar
import importlib.util
import json
import re
import datetime as dt
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, HTTPRedirectHandler, Request

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert __debug__ and urlsplit(h.base).hostname in ("localhost", "127.0.0.1")
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees") == [["1"]]

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None

sessions = {}
def browser(name, password=None):
    jar = http.cookiejar.CookieJar()
    h.http, h.csrf_token, h.cookie = build_opener(HTTPCookieProcessor(jar), h.LocalRedirect()), {}, jar
    sessions[name] = h.http, h.csrf_token, h.cookie
    page = h.request("login")
    if password:
        h.check("login-form" not in h.post("login", {"username":name,"password":password}, page), name + " login")

def use(name):
    h.http, h.csrf_token, h.cookie = sessions[name]

def response(path, data=None, method=None):
    client = build_opener(HTTPCookieProcessor(h.cookie), NoRedirect())
    req = Request(h.base + "/" + path, data=None if data is None else urlencode({**data, **h.csrf_token},doseq=True).encode(),
                  headers={"X-Requested-With":"XMLHttpRequest"}, method=method)
    try:
        with client.open(req,timeout=20) as res:
            return res.status, res.headers.get("Location","")
    except HTTPError as error:
        return error.code, error.headers.get("Location","")

def denied(path, data=None, method=None):
    status, location = response(path, data, method)
    h.check(status in (401,403,404,405) or status in (302,303) and "no_access" in location,
            "denied " + ("POST " if data is not None else "GET ") + path, (status, location))

def allowed(path):
    status, location = response(path)
    h.check(status == 200, "authorized GET " + path, (status,location))

protected = [
    "sales", "sales/manage", "sales/receipt/1", "sales/invoice/1",
    "customers", "customers/receivables", "customers/statement/1",
    "receivings", "quick_receipts", "supplier-payables", "purchase-fx",
    "purchase-supplier-reports", "fx-retail", "opening-balances",
    "collections/account/1", "collections/receipt/1", "collections/correction/1",
    "cash_drawers", "cashups/history", "reports", "reports/summary_sales",
    "items", "items/inventoryDeficitSettings", "inventorycosting", "expenses",
    "employees", "office", "config", "office/print-settings", "office/payment-methods",
    "office/pricing-settings", "plugins", "taxes", "tax_categories", "tax_codes", "tax_jurisdictions",
    "item_kits", "suppliers", "expenses_categories", "giftcards", "attributes", "messages",
]
browser("guest")
for p in protected:
    denied(p)
browser("admin","pointofsale")
password = "RouteFixture123!"
def employee(name,grants):
    use("admin")
    fields = {"first_name":"Route","last_name":name,"username":name,"password":password,
        "phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"",
        "country":"","comments":"","language":"en:english","email":"","grant_home":"home"}
    for grant in grants:
        fields["grant_"+grant] = grant
        fields["menu_group_"+grant] = "home"
    result = h.json_ok(h.post("employees/save", fields, h.request("employees")), "employee " + name)
    return int(result["id"])

cashier = employee("route_cashier", ["sales","sales_stock"])
child = employee("route_child", ["sales_stock","sales_change_price"])
category = employee("route_category", ["expenses_categories"])
reporter = employee("route_reporter", ["reports","reports_sales"])
customer = employee("route_customer", ["customers"])
receiver = employee("route_receiver", ["receivings","receivings_stock"])
stock_user = employee("route_stock", ["items","items_stock"])
browser("route_cashier",password)
allowed("sales")
allowed("cash_drawers")
for p in protected:
    if p not in ("sales","cash_drawers"):
        denied(p)
for p in ("sales/delete/1","sales/save/1","sales/unsuspend","collections/account/1",
    "collections/correction/1","supplier-payables/invoice/1/pay","purchase-fx/record",
    "fx-retail/approve","opening-balances/approve","cash_drawers/configure",
    "items/saveInventory/1","receivings/stockWindow","employees/save","config/saveGeneral",
    "office/payment-methods","office/print-settings","office/pricing-settings"):
    denied(p,{})
# Wrong verbs, internal helper entry points, double encoding and unknown dispatch.
for p in ("sales/add","sales/deleteItem/1","sales/complete","sales/discardsuspendedsale",
    "receivings/complete","secure_controller/checkNumeric","sales/_filtered/1",
    "sales/getIndex","reports/summary%255Fcustomers","reports/unknown"):
    denied(p)
browser("route_child",password)
denied("sales")
denied("cash_drawers")
denied("sales/add",{})
browser("route_category",password)
allowed("expenses_categories")
denied("expenses")
denied("expenses/save",{})
browser("route_reporter",password)
allowed("reports")
allowed("reports/summary_sales")
denied("reports/summary_customers")
denied("reports/summary_CUSTOMERS/2000-01-01/2099-12-31/all/all")
denied("reports/graphical_summary_customers")
denied("reports/detailed_receivings")
denied("reports/get_detailed_receivings_row/1")
denied("reports/summary_sales",{})
denied("sales")
browser("route_customer",password)
allowed("customers")
for p in ("customers/receivables","customers/collectionQueue","customers/statement/1",
          "customers/statementPrint/1","customers/activity/1","collections/account/1","opening-balances"):
    denied(p)
browser("route_receiver",password)
allowed("receivings")
allowed("quick_receipts")
for p in ("purchase-fx","fx-retail","supplier-payables","purchase-supplier-reports","receivings/stockControl","receivings/receipt/1"):
    denied(p)
for p in ("purchase-fx/record","fx-retail/approve","supplier-payables/invoice/1/open","receivings/stockWindow"):
    denied(p,{})
# Permission changes apply at next request, not just after re-login.
use("admin")
h.json_ok(h.post("employees/save/"+str(cashier),{
    "first_name":"Route","last_name":"route_cashier","username":"route_cashier","password":"",
    "language":"en:english","email":"","grant_home":"home"},h.request("employees")), "remove cashier grants")
use("route_cashier")
denied("sales")
denied("sales/add",{})
for table in ("sales","receivings","expenses","pos_cash_shifts","customer_collection_receipts","purchase_supplier_payments"):
    h.check(h.db("SELECT COUNT(*) FROM T_"+table) == [["0"]], "no unauthorized financial writes: "+table)
# Add an isolated second location. Deleting an item resets all locations,
# so a staff member authorized for only the first location must be refused.
use("admin")
h.db("INSERT INTO T_stock_locations(location_name,deleted,is_default,sort_order) VALUES ('Route protected warehouse',0,0,1)")
location = int(h.db("SELECT location_id FROM T_stock_locations WHERE location_name='Route protected warehouse'")[0][0])
h.db(f"INSERT INTO T_permissions(permission_id,module_id,location_id) VALUES ('items_route_protected','items',{location})")
h.db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES ('items_route_protected',1,'--')")
item = h.json_ok(h.post("items/save", {"name":"Route protected stock","category":"Fixture","item_number":"2000000000114",
    "description":"","tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,"unit_price":200,"cost_price":150,
    "reorder_level":0,"pack_name":"piece","quantity_1":5,f"quantity_{location}":8},h.request("items")), "protected stock item")["id"]
before = h.db(f"SELECT location_id,quantity FROM T_item_quantities WHERE item_id={int(item)} ORDER BY location_id")
browser("route_stock",password)
allowed("items")
denied(f"items/negativeStockHistory/{item}/{location}")
denied("items/delete", {"ids[]":[item]})
h.check(h.db(f"SELECT location_id,quantity FROM T_item_quantities WHERE item_id={int(item)} ORDER BY location_id") == before,
        "denied deletion preserves stock in every location")
h.check(h.db(f"SELECT deleted FROM T_items WHERE item_id={int(item)}") == [["0"]], "global deletion not applied")
use("admin")
for p in ("sales","receivings","customers","items","employees","cash_drawers","office","config","reports",
    "reports/summary_customers","expenses","supplier-payables","opening-balances","purchase-fx","fx-retail"):
    allowed(p)
print("Route authorization acceptance complete.")
