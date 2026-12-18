#!/usr/bin/env python3
"""Exercise strict POS inventory policy through localhost HTTP against a disposable database."""
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

helper_path = str(Path(__file__).with_name("pos-phase1.py"))
fx = run_path(helper_path)
db, check, request, post, json_ok, fdata, os, re, cash = (
    fx[k] for k in ("db", "check", "request", "post", "json_ok", "fdata", "os", "re", "cash")
)
site = fx["urlsplit"](fx["base"])
check(site.scheme == "http" and site.hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"(?:os)?pos[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*", fx["schema"])
      and db("SELECT DATABASE()") == [[fx["schema"]]], "POS-15 extra: loopback disposable database")
check(db("SELECT COUNT(*) FROM T_sales") == [["0"]], "POS-15 extra: initially empty sales fixture")

credentials = {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
               "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}

def login(client, user):
    client["post"]("login", credentials | {"username": user}, client["request"]("login"))

login(fx, credentials["username"])
page = request("config")
locale = fdata(page, "locale_config_form")
locale.update({"language": "ar-EG:arabic", "number_locale": "en_US", "currency_symbol": "ر.ي",
               "currency_code": "YER", "timezone": "Asia/Aden", "dateformat": "Y-m-d",
               "timeformat": "H:i:s", "currency_decimals": "2", "tax_decimals": "2",
               "quantity_decimals": "3", "cash_decimals": "2", "country_codes": "YE",
               "payment_reference_code_min": "3", "payment_reference_code_max": "40"})
locale.pop("date_or_time_format", None)
json_ok(post("config/saveLocale", locale, page), "POS-15 extra: Arabic and three quantity decimals")
post("config/inventoryPolicy", {"mode": "block"}, request("config/inventoryPolicy"))
check(db("SELECT value FROM T_app_config WHERE `key`='inventory_sale_policy'") == [["block"]],
      "POS-15 extra: owner set strict mode")

def seed(name, quantity, *, service=False, serialized=False):
    fields = {"name": name, "category": "POS15-EXTRA", "item_number": name, "description": "",
              "tax_names[]": [""], "tax_percents[]": [""], "receiving_quantity": 1, "qty_per_pack": 1,
              "unit_price": 400, "cost_price": 10, "reorder_level": 0, "pack_name": "weight",
              "quantity_1": quantity, "stock_type": int(service)}
    if serialized:
        fields["is_serialized"] = "1"
    return int(json_ok(post("items/save", fields, request("items")), "POS-15 extra: seed " + name)["id"])

def quantity(item):
    return fx["Decimal"](db(f"SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id=1")[0][0])

def movements(item):
    return db(f"SELECT trans_inventory FROM T_inventory WHERE trans_items={item} ORDER BY trans_id")

def cart(client, item, copies):
    r, p = client["request"], client["post"]
    page = p("sales/changeMode", {"mode": "sale"}, r("sales"))
    for _ in range(copies):
        page = p("sales/add", {"item": item}, page)
    return page

def complete(client, page, amount):
    p = client["post"]
    page = p("sales/addPayment", {"payment_type": cash, "amount_tendered": amount,
                                  "complete_after_payment": "0"}, page)
    key = re.search(r'name="inventory_request_key" value="([0-9a-f]{32})"', page)[1]
    return p("sales/complete", {"inventory_request_key": key}, page)

service = seed("POS15-SERVICE", "0", service=True)
before = movements(service)
receipt = complete(fx, cart(fx, "POS15-SERVICE", 1), "400")
check("POS15-SERVICE" in receipt and "يتجاوز رصيد الموقع" not in receipt and fx["sales_count"]() == 1
      and movements(service) == before and quantity(service) == 0,
      "POS-15 strict mode exempts the service and creates no stock movement")

stock = seed("POS15-WEIGHT", "0.200", serialized=True)
page = cart(fx, "POS15-WEIGHT", 2)
lines = re.findall(r'id="cart_(\d+)"', page)
check(len(lines) == 2, "POS-15 extra: same item occurs on two independent serialized lines")

def edit(page, line, amount):
    fields = fdata(page, "cart_" + line)
    fields.update(quantity=amount, discount_type=0, discounted_total="")
    return post("sales/editItem/" + line, fields, page)

for line in lines:
    page = edit(page, line, "0.125")
initial = movements(stock)
denied = complete(fx, page, "100")
check("يتجاوز رصيد الموقع" in denied and "0.250" in denied and fx["sales_count"]() == 1
      and quantity(stock) == fx["Decimal"]("0.200") and movements(stock) == initial,
      "POS-15 aggregate 0.250 across two separate lines exceeds 0.200; no partial stock write")
page = edit(denied, lines[-1], "0.050")
approved = complete(fx, page, "70")
check("يتجاوز رصيد الموقع" not in approved and fx["sales_count"]() == 2
      and quantity(stock) == fx["Decimal"]("0.025") and sorted(movements(stock)[-2:]) == [["-0.050"], ["-0.125"]],
      "POS-15 approves corrected weighted sale with exact 0.025 left", (fx["sales_count"](), quantity(stock), movements(stock)[-2:]))

held = seed("POS15-HELD", "3")
page = cart(fx, "POS15-HELD", 2)
before = movements(held)
post("sales/suspend", {}, page)
suspended = int(db("SELECT sale_id FROM T_sales WHERE sale_status=1")[0][0])
check(quantity(held) == 3 and movements(held) == before, "POS-15 suspended sale does not hold/deduct inventory")
other = run_path(helper_path)
login(other, credentials["username"])
competing = complete(other, cart(other, "POS15-HELD", 2), "800")
check(quantity(held) == 1 and "يتجاوز رصيد الموقع" not in competing,
      "POS-15 independent register sold two units while first register was suspended")
resumed = post("sales/unsuspend", {"suspended_sale_id": str(suspended)}, request("sales/suspended"))
before = movements(held)
denied = complete(fx, resumed, "800")
check("يتجاوز رصيد الموقع" in denied and quantity(held) == 1 and movements(held) == before
      and db(f"SELECT sale_status FROM T_sales WHERE sale_id={suspended}") == [["1"]]
      and db(f"SELECT COUNT(*) FROM T_sales_payments WHERE sale_id={suspended}") == [["0"]],
      "POS-15 resumed sale revalidates available stock and is left suspended without payment")

db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS15','Restricted','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos15restricted',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS15' AND p.last_name='Restricted';"
   "INSERT INTO T_grants(permission_id,person_id) SELECT 'config',person_id FROM T_employees WHERE username='pos15restricted';")
limited = run_path(helper_path)
login(limited, "pos15restricted")
config = limited["request"]("config")
check('general_config_form' in config, "POS-15 non-admin has config access")
for method in ("read", "write"):
    try:
        if method == "read":
            limited["request"]("config/inventoryPolicy")
        else:
            limited["post"]("config/inventoryPolicy", {"mode": "silent"}, config)
    except HTTPError as error:
        check(error.code == 403, "POS-15 non-admin blocked from policy " + method)
    else:
        check(False, "POS-15 non-admin gained policy " + method)
check(db("SELECT value FROM T_app_config WHERE `key`='inventory_sale_policy'") == [["block"]]
      and db("SELECT COUNT(*) FROM T_inventory_policy_changes") == [["1"]],
      "POS-15 rejected write changes neither policy nor audit")
