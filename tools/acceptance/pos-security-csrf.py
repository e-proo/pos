#!/usr/bin/env python3
"""Isolated HTTP regression for employee passwords and browser mutations.
Run only on a disposable, migrated localhost test database, using pos-phase1.py helpers.
Never uses email or webhook delivery.
"""
import datetime
import importlib.util
import json
import re
from pathlib import Path
from urllib.error import HTTPError

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_items") == [["0"]]

def refused(path, data=None, status=(403, 404, 405)):
    try:
        h.request(path, data)
    except HTTPError as exc:
        return exc.code in status
    return False

def require_post(path, token_page):
    h.check(refused(path, status=(404, 405)), "GET denied: " + path)
    h.check(refused(path, {}, status=(403,)), "POST without CSRF denied: " + path)
    h.check(refused(path, {next(iter(h.csrf_token)): "invalid"}, status=(403,)), "POST invalid CSRF denied: " + path)

login = h.request("login")
h.check(bool(h.csrf_token), "login form issues CSRF token")
h.check(refused("login", {"username":"admin", "password":"pointofsale"}, status=(403,)), "login requires CSRF")
h.check(refused("migrate", {}, status=(403,)), "migration requires CSRF")
h.check(refused("migrate", status=(302,404,405)), "migration GET cannot run")
auth = h.post("login", {"username":"admin","password":"pointofsale"}, login)
h.check("login-form" not in auth, "valid login works")
config=h.request("config")
locale=h.fdata(config,"locale_config_form")
locale.update({"language":"en:english","number_locale":"en_US","currency_symbol":"YER","currency_code":"YER",
               "timezone":"Asia/Aden","dateformat":"Y-m-d","timeformat":"H:i:s","currency_decimals":"0","quantity_decimals":"0",
               "tax_decimals":"2","cash_decimals":"0","country_codes":"YE","payment_reference_code_min":"3","payment_reference_code_max":"40"})
locale.pop("date_or_time_format",None)
h.json_ok(h.post("config/saveLocale",locale,config),"isolated fixture locale")


def employee(name, password, employee_id=None):
    data = {"first_name":"Fixture","last_name":name,"username":name,"password":password,"phone_number":"",
            "address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"",
            "language":"en:english","email":"","grant_home":"home"}
    path = "employees/save" + ("/"+str(employee_id) if employee_id else "")
    return json.loads(h.post(path, data, h.request("employees")))

for name, password in [("weak", "x"), ("blank", ""), ("short_arabic", "مثال")]:
    h.check(not employee(name,password)["success"], "reject employee password: "+name)
h.check(h.db("SELECT COUNT(*) FROM T_employees WHERE username IN ('weak','blank','short_arabic')") == [["0"]], "no rejected accounts persisted")
employee_id = employee("secure_fixture", "SecureTest123!")["id"]
h.check(int(employee_id)>0, "valid employee created")
original = h.db("SELECT password FROM T_employees WHERE person_id="+str(employee_id))
h.check(employee("secure_fixture", "", employee_id)["success"], "blank edit allowed")
h.check(not employee("secure_fixture", "x", employee_id)["success"], "weak edit rejected")
h.check(h.db("SELECT password FROM T_employees WHERE person_id="+str(employee_id)) == original, "existing password preserved")

loc=h.db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0]
h.json_ok(h.post("items/save", {"name":"Security Fixture","category":"Fixture","item_number":"2000000000015","description":"",
    "tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,"unit_price":200,"cost_price":150,
    "reorder_level":0,"pack_name":"piece",f"quantity_{loc}":10},h.request("items")),"item created")
customer=h.json_ok(h.post("customers/save",{"first_name":"Fixture","last_name":"Customer","discount":"","package_id":"",
    "email":"","phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"",
    "tax_id":"","account_number":"","company_name":"","sales_tax_code_id":"","date":datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
    "employee_id":1},h.request("customers")),"customer created")["id"]

def action(page, route):
    m=re.search(r'<form action="[^"]*/('+route+r'[^"]*)"',page,re.I)
    h.check(bool(m),"POST form renders: "+route)
    return m.group(1)

page=h.post("sales/add",{"item":"2000000000015"},h.request("sales"))
delete=action(page,r"sales/deleteItem/\d+")
require_post(delete,page)
h.check("Security Fixture" in h.request("sales"),"invalid delete leaves cart intact")
page=h.post(delete,{},page)
h.check("Security Fixture" not in page,"valid POST deletes cart item")
page=h.post("sales/selectCustomer",{"customer":customer},h.request("sales"))
remove=action(page,"sales/removeCustomer")
require_post(remove,page)
h.check("Fixture Customer" in h.request("sales"),"invalid removal preserves customer")
page=h.post(remove,{},page)
h.check("Fixture Customer" not in page,"valid POST removes customer")
page=h.post("receivings/add",{"item":"2000000000015"},h.request("receivings"))
delete=action(page,r"receivings/deleteItem/\d+")
require_post(delete,page)
h.check("Security Fixture" in h.request("receivings"),"invalid delete leaves receipt cart intact")
page=h.post(delete,{},page)
h.check("Security Fixture" not in page,"valid POST removes receiving item")

supplier_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country',
                                 'comments','gender','agency_name','category','account_number','tax_id'), '')
supplier_fields.update(first_name='Fixture', last_name='Supplier', company_name='Security Supplier')
supplier = int(h.json_ok(h.post('suppliers/save', supplier_fields, h.request('suppliers')), 'supplier fixture')['id'])
page=h.post("receivings/selectSupplier",{"supplier":supplier},h.request("receivings"))
remove=action(page,"receivings/removeSupplier")
require_post(remove,page)
h.check("Security Supplier" in h.request("receivings"),"invalid removal leaves supplier intact")
page=h.post(remove,{},page)
h.check("Security Supplier" not in page,"valid POST removes supplier")

# Do not contact anyone: verify the remaining handlers reject requests before execution.
for path in ["sales/deletePayment/Q2FzaA","sales/discardsuspendedsale","sales/sendPdf/1","sales/sendReceipt/1"]:
    require_post(path, h.request("sales"))
h.check(h.db("SELECT COUNT(*) FROM T_sales") == [["0"]], "no sales posted by security checks")

if __import__("os").environ.get("POS_SECURITY_BROWSER") == "1":
    from playwright.sync_api import sync_playwright, expect
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=__import__("os").environ.get("POS_CHROMIUM_EXECUTABLE"), args=["--no-sandbox","--no-zygote","--disable-dev-shm-usage","--no-proxy-server"])
        for width in (390,1280):
            ctx = browser.new_context(viewport={"width":width,"height":900})
            ctx.route("**/*", lambda route: route.continue_() if route.request.url.startswith(h.base+"/") else route.abort())
            page = ctx.new_page()
            page.goto(h.base+"/login")
            page.locator("#input-username").fill("admin")
            page.locator("input[name=password]").fill("pointofsale")
            page.locator("#submit-button").click()
            page.wait_for_url(lambda url: not url.rstrip("/").endswith("/login"))
            for section in ("sales","receivings"):
                page.goto(h.base+"/"+section)
                page.evaluate("window.testSecurityContinuity=true")
                page.locator("#item").fill("2000000000015")
                page.locator("#item").press("Enter")
                form=page.locator(f'form[action*="{section}/deleteItem/"]')
                expect(form).to_have_count(1)
                with page.expect_response(lambda res: f"/{section}/deleteItem/" in res.url) as pending:
                    form.locator("button").click()
                response=pending.value
                h.check(response.request.method=="POST" and "csrf_ospos_v4" in (response.request.post_data or "") and response.ok,f"{section}: browser POST and CSRF {width}px")
                expect(form).to_have_count(0)
                h.check(page.evaluate("window.testSecurityContinuity===true"),f"{section}: draft page continuity {width}px")
            ctx.close()
        browser.close()
