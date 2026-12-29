#!/usr/bin/env python3
"""Defensive HTTP checks on an isolated, freshly migrated POS on a guarded router.
No live files, external providers, production credentials, or real financial records.
"""
import base64
import csv
import datetime
import http.cookiejar
import importlib.util
import io
import json
import re
import secrets
from pathlib import Path
from html import unescape
from urllib.error import HTTPError
from urllib.parse import urlencode, quote, urlsplit
from urllib.request import Request, build_opener, HTTPCookieProcessor, HTTPRedirectHandler

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
spec = importlib.util.spec_from_file_location("acceptance", HERE / "pos-phase1.py")
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert __debug__ and urlsplit(h.base).hostname in ("127.0.0.1", "localhost")
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees") == [["1"]]

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args):
        return None

def response(path, client=None):
    client=client or build_opener(HTTPCookieProcessor(h.cookie), NoRedirect())
    req=Request(h.base+"/"+path,headers={"Accept":"application/json"})
    try:
        with client.open(req,timeout=25) as res:
            return res.status,res.read()
    except HTTPError as exc:
        body=exc.read()
        if exc.code in (301,302,303,307,308):
            body+=exc.headers.get("Location","").encode()
        return exc.code,body

def browser(username=None,password=None):
    h.cookie=http.cookiejar.CookieJar()
    h.http=build_opener(HTTPCookieProcessor(h.cookie),h.LocalRedirect())
    h.csrf_token={}
    page=h.request("login")
    if username:
        auth=h.post("login",{"username":username,"password":password},page)
        h.check("login-form" not in auth,"login "+username)
    return (h.http,h.cookie,h.csrf_token)

def select(client):
    h.http,h.cookie,h.csrf_token=client

# Deliberately placed, entirely synthetic canaries: prove the local router
# rejects an executable-looking file, a backup and hidden metadata even when
# they physically exist under the upload directory. Always clean them up.
canary=secrets.token_hex(12)
test_dir=ROOT/"public/uploads/item_pics"
paths=[]
try:
    for ext in (".php",".php.jpg",".sql",".env"):
        f=test_dir/("pos-canary-"+canary+ext)
        f.write_text("POS_SECURITY_CANARY_"+canary,encoding="utf-8")
        paths.append(f)
        status,body=response("uploads/item_pics/"+f.name)
        h.check(status in (403,404) and canary.encode() not in body,"direct static upload denied "+ext,status)
    for path in (".env",".env.bak","app/Config/Database.php","writable/logs/",
                 "vendor/composer/installed.json","tests/Controllers/LoginTest.php",
                 "tools/serve-pos.php","uploads/item_pics/.gitignore","%2e%2e/.env"):
        status,body=response(path)
        h.check(status in (403,404),"private path denied: "+path,status)
    h.check(response("css/login.css")[0]==200,"ordinary static CSS remains available")
finally:
    for f in paths:
        f.unlink(missing_ok=True)

admin=browser("admin","pointofsale")
config_page=h.request("config")
locale=h.fdata(config_page,"locale_config_form")
locale.update({"language":"en:english","number_locale":"en_US","dateformat":"Y-m-d","timeformat":"H:i:s",
    "currency_symbol":"YER","currency_code":"YER","timezone":"Asia/Aden","currency_decimals":"0","tax_decimals":"2",
    "quantity_decimals":"0","cash_decimals":"0","country_codes":"YE","payment_reference_code_min":"3","payment_reference_code_max":"40"})
locale.pop("date_or_time_format",None)
h.json_ok(h.post("config/saveLocale",locale,config_page),"isolated locale")
password="FixtureMedia123!"
def employee(username,grants):
    fields={"first_name":"Fixture","last_name":username,"username":username,"password":password,
            "phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"",
            "comments":"","language":"en:english","email":"","grant_home":"home"}
    for grant in grants:
        fields["grant_"+grant]=grant
        fields["menu_group_"+grant]="home"
    return int(h.json_ok(h.post("employees/save",fields,h.request("employees")),"employee "+username)["id"])

cashier=employee("media_cashier",["sales","sales_stock"])
staff=employee("media_staff",["employees"])
customer=int(h.json_ok(h.post("customers/save",{"first_name":"Fixture","last_name":"Private Customer","discount":"","package_id":"",
    "email":"customer-fixture@example.invalid","phone_number":"1234567","address_1":"","address_2":"","city":"","state":"",
    "zip":"","country":"","comments":"","tax_id":"","account_number":"","company_name":"",
    "sales_tax_code_id":"","date":datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),"employee_id":1},h.request("customers")),
    "private customer fixture")["id"])

# Multiform data including CSRF. Original upload bytes are never trusted.
def multipart(path, fields, file_field, filename, content, mime, as_json=True):
    boundary="pos-security-"+secrets.token_hex(12)
    data=[]
    for key,value in {**fields,**h.csrf_token}.items():
        for part in (value if isinstance(value,list) else [value]):
            data.extend([f"--{boundary}\r\nContent-Disposition: form-data; name=\"{key}\"\r\n\r\n{part}\r\n".encode()])
    data.extend([f"--{boundary}\r\nContent-Disposition: form-data; name=\"{file_field}\"; filename=\"{filename}\"\r\nContent-Type: {mime}\r\n\r\n".encode(),
                 content, f"\r\n--{boundary}--\r\n".encode()])
    req=Request(h.base+"/"+path,data=b"".join(data),headers={"Content-Type":"multipart/form-data; boundary="+boundary,"X-Requested-With":"XMLHttpRequest"})
    with h.http.open(req,timeout=30) as res:
        raw=res.read()
        return json.loads(raw) if as_json else raw.decode()

# Opening balances retain UTF-8 BOM handling and reject binary imports before preview.
h.request("opening-balances")
effective=datetime.datetime.now().strftime("%Y-%m-%d")
opening_header="customer_id,reference,amount,due_date\n"
opening_csv=("\ufeff"+opening_header+f"{customer},SECURITY-OPENING,150,\n").encode()
preview=multipart("opening-balances/preview",{"effective_date":effective},"balances","opening.csv",opening_csv,"text/csv",False)
h.check("SECURITY-OPENING" in preview and h.db("SELECT COUNT(*) FROM T_customer_opening_balances")==[["0"]],"valid BOM opening CSV previews without writes")
h.request("opening-balances")
try:
    multipart("opening-balances/preview",{"effective_date":effective},"balances","opening.csv",opening_csv+b"\x00","text/csv",False)
except HTTPError as error:
    h.check(error.code==422,"binary opening CSV rejected")
else:
    h.check(False,"binary opening CSV rejected")

loc=h.db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0]
fields={"name":"Security Media Item","category":"Fixture","item_number":"2000000000155","description":"",
        "tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,"unit_price":9876,"cost_price":4321,
        "reorder_level":0,"pack_name":"piece",f"quantity_{loc}":5}
h.request("items")
# Known valid 1x1 raster with harmless trailing marker, removed by re-encoding.
from PIL import Image
out=io.BytesIO(); Image.new("RGB",(8,8),(20,110,60)).save(out,format="PNG")
png=out.getvalue()
marker=("POS_IMAGE_TRAILER_"+canary).encode()
logo_fields={"company":"Security Fixture Shop","address":"Fixture","phone":"1234567","email":"","fax":"","website":"","return_policy":""}
logo=multipart("config/saveInfo",logo_fields,"company_logo","store.png",png+marker,"image/png")
h.check(logo["success"],"valid company logo accepted")
logo_name=h.db("SELECT value FROM T_app_config WHERE `key`='company_logo'")[0][0]
status,body=response("uploads/"+logo_name)
h.check(status==200 and body.startswith(b"\x89PNG") and marker not in body,"company logo re-encoded and served safely")
anonymous=build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
with anonymous.open(h.base+"/login",timeout=25) as page:
    login_page=unescape(page.read().decode("utf-8"))
h.check("/login/logo" in login_page and "/uploads/"+logo_name not in login_page,
        "anonymous sign-in uses application logo route, not persistent static mapping")
with anonymous.open(h.base+"/login/logo",timeout=25) as media:
    h.check(media.status==200 and media.headers.get_content_type()=="image/png"
            and media.headers.get("X-Content-Type-Options")=="nosniff"
            and "no-store" in media.headers.get("Cache-Control","")
            and media.read()==body,"current configured raster logo available without session")
with anonymous.open(h.base+"/login/logo?name=outside.php",timeout=25) as media:
    h.check(media.status==200 and media.read()==body,"logo request cannot select a different file")
h.check(response("login/logo/other.png",anonymous)[0] in (302,403,404),
        "anonymous logo route has no filename parameter")
h.check("/login/logo" in unescape(h.request("config")),"settings logo preview uses application route")
invalid_logo=multipart("config/saveInfo",{**logo_fields,"company":"Unexpected change"},"company_logo","active.svg",b"<svg/>","image/svg+xml")
h.check(not invalid_logo["success"] and h.db("SELECT value FROM T_app_config WHERE `key`='company'")==[["Security Fixture Shop"]],
        "invalid logo leaves store settings unchanged")
invalid=multipart("items/save",fields,"items_image","fake.png",b"not an image","image/png")
h.check(not invalid["success"] and h.db("SELECT COUNT(*) FROM T_items WHERE item_number='2000000000155'")==[["0"]],
        "invalid image leaves item untouched")
svg=multipart("items/save",fields,"items_image","active.svg",b'<svg xmlns="http://www.w3.org/2000/svg"/>',"image/svg+xml")
h.check(not svg["success"],"active SVG upload rejected")
created=multipart("items/save",fields,"items_image","catalog.png",png+marker,"image/png")
h.check(created["success"],"valid PNG upload accepted")
item=int(created["id"])
first=h.db(f"SELECT pic_filename FROM T_items WHERE item_id={item}")[0][0]
h.check(re.fullmatch(r"pos-[a-f0-9]{32}\.png",first) is not None,"image saved under random safe name")
status,body=response("uploads/item_pics/"+first)
h.check(status==200 and body.startswith(b"\x89PNG") and marker not in body,"re-encoded image strips appended content")
updated=multipart("items/save/"+str(item),fields,"items_image","catalog.png",png,"image/png")
h.check(updated["success"],"same client filename can be uploaded again")
second=h.db(f"SELECT pic_filename FROM T_items WHERE item_id={item}")[0][0]
h.check(first!=second and (test_dir/first).is_file(),"second upload does not overwrite first image")
status,body=response("items/PicThumb/"+second)
h.check(status==200 and body.startswith(b"\x89PNG"),"verified item thumbnail served")
with admin[0].open(h.base+"/items/picImage/"+second,timeout=25) as media:
    h.check(media.status==200 and media.headers.get_content_type()=="image/png"
            and media.headers.get("X-Content-Type-Options")=="nosniff"
            and "no-store" in media.headers.get("Cache-Control","")
            and media.read()==(test_dir/second).read_bytes(),"authorized full item image served without static mapping")
h.check("/items/picImage/"+second in unescape(h.request("items/view/"+str(item))),"item editor uses verified full-image route")
h.check(response("items/picImage/"+second,anonymous)[0] in (301,302,401,403),"full item image requires session")
for unsafe in ("%2e%2e%2f.env","%2a.png","pos-canary.php.jpg","active.svg","missing.png"):
    for route in ("items/PicThumb/","items/picImage/"):
        status,_=response(route+unsafe)
        h.check(status in (400,403,404),"unsafe or missing raster request rejected "+route+unsafe)

# Legacy CSV image reference cannot become a path or wildcard.
header=next(csv.reader(io.StringIO(h.request("items/generateCsvFile").lstrip("\ufeff"))))
row=dict.fromkeys(header,"")
row.update({"Id":"0","Barcode":"2000000000223","Item Name":"CSV unsafe image fixture","Category":"Fixture",
            "Cost Price":"100","Unit Price":"150","Reorder Level":"0","Image":"../../.env"})
for col in header:
    if col.startswith("location_"): row[col]="0"
buf=io.StringIO(); writer=csv.DictWriter(buf,fieldnames=header);writer.writeheader();writer.writerow(row)
bad=multipart("items/importCsvFile",{},"file_path","unsafe.csv",buf.getvalue().encode(),"text/csv")
h.check(not bad["success"] and h.db("SELECT COUNT(*) FROM T_items WHERE item_number='2000000000223'")==[["0"]],
        "CSV path reference rejected atomically")
bad_customer=multipart("customers/importCsvFile",{},"file_path","fake.csv",b"bad\x00binary","text/csv")
h.check(not bad_customer["success"],"binary customer CSV rejected")
# Positive import uses the same schema and keeps the ordinary inventory action.
row["Image"]=""; row["Barcode"]="2000000000224"; row["Item Name"]="CSV safe fixture"
buf=io.StringIO();writer=csv.DictWriter(buf,fieldnames=header);writer.writeheader();writer.writerow(row)
good=multipart("items/importCsvFile",{},"file_path","good.csv",buf.getvalue().encode(),"text/csv")
h.check(good["success"],"valid item CSV still imports")

# Settings cannot expose the existing reCAPTCHA secret in HTML; ordinary blank
# save preserves the configured value. Keep reCAPTCHA disabled throughout.
page=h.request("config")
general=h.fdata(page,"general_config_form")
general.update({"suggestions_first_column":"name","suggestions_second_column":"cost_price",
                "suggestions_third_column":"","gcaptcha_secret_key":"POS_SECRET_"+canary})
general.pop("gcaptcha_enable",None)
h.json_ok(h.post("config/saveGeneral",general,page),"configure search costing and synthetic secret")
page=h.request("config")
h.check("POS_SECRET_"+canary not in page,"stored CAPTCHA secret not rendered into HTML")
general=h.fdata(page,"general_config_form");general.pop("gcaptcha_enable",None);general["gcaptcha_secret_key"]=""
h.json_ok(h.post("config/saveGeneral",general,page),"blank secret field preserves secret")
h.check(h.db("SELECT value FROM T_app_config WHERE `key`='gcaptcha_secret_key'")==[["POS_SECRET_"+canary]],"secret preserved in storage")

# Only authorized staff may see configured cost suggestions; direct access to
# financial reports and customer balance data remains enforced by the server.
admin_suggestions=h.request("sales/itemSearch?term=2000000000155")
h.check("4321" in admin_suggestions.replace(",",""),"authorized admin cost suggestion visible")
cashier_browser=browser("media_cashier",password)
suggest=h.request("sales/itemSearch?term=2000000000155")
h.check("Security Media Item" in suggest and "4321" not in suggest.replace(",",""),"cashier search retains item but hides cost")
for path in ("items","items/picImage/"+second,"reports","customers/receivables","sales/manage","config"):
    status,body=response(path)
    h.check(status in (401,403,404) or b"no_access" in body or b"no access" in body.lower(),
            "cashier cannot directly access "+path,status)
staff_browser=browser("media_staff",password)
status,_=response("employees/row/"+str(customer))
h.check(status==404,"employee directory cannot return a customer's person record")
select(admin)

# Query tampering and bound values: retain normal matching and deny attempts
# to alter internal filter scopes. Do not test against real business data.
day=datetime.datetime.now().strftime("%Y-%m-%d")
q={"search":"Security Media Item","start_date":"2010-01-01","end_date":day,"stock_location":loc,
   "limit":"10","offset":"0","sort":"items.item_id","order":"asc"}
status,body=response("items/search?"+urlencode(q))
h.check(status==200 and json.loads(body)["total"]==1,"ordinary inventory search")
h.check("/items/picImage/"+second in unescape(json.loads(body)["rows"][0]["item_pic"]),
        "inventory image rollover uses verified full-image route")
q["search"]="no-result-' OR 1=1 --"
q["sort"]="items.item_id DESC, (SELECT 1)"
q["order"]="RANDOM"
status,body=response("items/search?"+urlencode(q))
h.check(status==200 and json.loads(body)["total"]==0,"hostile search is bound and sort falls back")
for path,field in (("sales/search","location_id"),("expenses/search","start_date"),("cashups/search","end_date")):
    status,_=response(path+"?"+urlencode({"search":"","start_date":"2010-01-01","end_date":day,"filters[]":field}))
    h.check(status==422,"internal filter override rejected "+path)
status,body=response("items/search?search[]=malformed&stock_location="+loc)
h.check(status in (400,422,500) and b"Trace" not in body and b"STACKPATH" not in body
        and ROOT.as_posix().encode() not in body and b"TypeError" not in body,
        "malformed query exposes no debug stack or internal paths",status)
h.check(h.db("SELECT COUNT(*) FROM T_sales")==[["0"]],"no unauthorized financial writes")
print("Sensitive-data security acceptance complete.")
# Remove only generated images belonging to this synthetic fixture.
if re.fullmatch(r"pos-[a-f0-9]{32}\.png",logo_name):
    (ROOT/"public/uploads"/logo_name).unlink(missing_ok=True)
for name in (first,second):
    if re.fullmatch(r"pos-[a-f0-9]{32}\.png",name):
        (test_dir/name).unlink(missing_ok=True)
