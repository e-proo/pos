#!/usr/bin/env python3
"""Scoped sale policy acceptance against an authenticated disposable loopback shop."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

helper = str(Path(__file__).with_name("pos-phase1.py"))
fx = run_path(helper)
db, check, request, post, json_ok, re = (fx[k] for k in ("db", "check", "request", "post", "json_ok", "re"))
site = fx["urlsplit"](fx["base"])
check(site.scheme == "http" and site.hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"(?:os)?pos[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*", fx["schema"])
      and db("SELECT DATABASE()") == [[fx["schema"]]] and fx["sales_count"]() == 0,
      "POS-19: empty isolated synthetic database")

def login(client, user="admin"):
    client["post"]("login", {"username": user, "password": "pointofsale"}, client["request"]("login"))

login(fx)
post("config/inventoryPolicy", {"mode": "block"}, request("config/inventoryPolicy"))

def seed(name, initial, category="POS19"):
    fields = {"name": name, "category": category, "item_number": name,
              "description": "", "tax_names[]": [""], "tax_percents[]": [""],
              "receiving_quantity": 1, "qty_per_pack": 1, "unit_price": 20,
              "cost_price": 10, "reorder_level": 0, "pack_name": "piece",
              "quantity_1": initial, "stock_type": 0}
    return int(json_ok(post("items/save", fields, request("items")), "seed " + name)["id"])

def rule(scope, target, mode, limit=""):
    post("config/inventoryRules", {"scope": scope, "target": target, "mode": mode,
                                   "max_deficit": limit}, request("config/inventoryRules"))

def register(client, name, qty):
    r, p = client["request"], client["post"]
    page = p("sales/changeMode", {"mode": "sale"}, r("sales"))
    for _ in range(qty):
        page = p("sales/add", {"item": name}, page)
    page = p("sales/addPayment", {"payment_type": fx["cash"], "amount_tendered": qty * 20,
                                  "complete_after_payment": "0"}, page)
    return page, re.search(r'name="inventory_request_key" value="([0-9a-f]{32})"', page)[1]

def sale(client, page, key, reason=None):
    payload = {"inventory_request_key": key}
    if reason is not None:
        payload["stock_exception_reason"] = reason
    return client["post"]("sales/complete", payload, page)

def stock(item):
    return db(f"SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id=1")[0][0]

def exceptions():
    return db("SELECT actor_id,mode,policy_source,available,required,floor,reason FROM T_inventory_sale_exceptions ORDER BY sale_id")

item = seed("POS19-SCOPED", 0)
rule("category", "POS19", "warn")
rule("item", item, "block")
page, key = register(fx, "POS19-SCOPED", 1)
result = sale(fx, page, key)
check(fx["sales_count"]() == 0 and stock(item) == "0.000", "item block wins over category warn")
post("sales/cancel", {}, result)
rule("item", item, "inherit", "2.000")
page, key = register(fx, "POS19-SCOPED", 2)
sale(fx, page, key)
check(stock(item) == "-2.000" and fx["sales_count"]() == 1 and exceptions() == [],
      "category warn wins over global block up to exact item limit")

db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS19','Cashier','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos19cashier',e.password,p.person_id,0,e.hash_version FROM T_employees e"
   " CROSS JOIN T_people p WHERE e.person_id=1 AND p.first_name='POS19' AND p.last_name='Cashier';"
   "INSERT INTO T_grants(permission_id,person_id) SELECT pp.permission_id,e.person_id"
   " FROM T_employees e CROSS JOIN T_permissions pp WHERE e.username='pos19cashier'"
   " AND (pp.permission_id='sales' OR (pp.module_id='sales' AND pp.location_id=1));")
cashier = run_path(helper)
login(cashier, "pos19cashier")
page, key = register(cashier, "POS19-SCOPED", 1)
check("stock_exception_reason" not in page, "cashier sees no manager exception")
sale(cashier, page, key, "Unapproved reason")
check(fx["sales_count"]() == 1 and stock(item) == "-2.000" and exceptions() == [],
      "cashier cannot use manager exception")

page, key = register(fx, "POS19-SCOPED", 1)
denied = sale(fx, page, key)
check(fx["sales_count"]() == 1 and stock(item) == "-2.000", "manager without reason cannot exceed cap")
approved = sale(fx, denied, key, "Emergency shelf replenishment")
check(fx["sales_count"]() == 2 and stock(item) == "-3.000"
      and exceptions() == [["1", "warn", "category", "-2.000", "1.000", "-2.000", "Emergency shelf replenishment"]],
      "one transaction records exact authorized exception and stock")
duplicate = sale(fx, approved, key, "Emergency shelf replenishment")
sale(fx, duplicate, key, "Different reason")
check(fx["sales_count"]() == 2 and stock(item) == "-3.000" and len(exceptions()) == 1,
      "retry and changed reason cannot create a second sale or exception")

item2 = seed("POS19-RACE", 3)
rule("item", item2, "silent", "1.000")
other = run_path(helper)
login(other)
p1, k1 = register(fx, "POS19-RACE", 3)
p2, k2 = register(other, "POS19-RACE", 3)
with ThreadPoolExecutor(max_workers=2) as pool:
    a = pool.submit(sale, fx, p1, k1)
    b = pool.submit(sale, other, p2, k2)
    a.result()
    b.result()
check(stock(item2) == "0.000" and fx["sales_count"]() == 3,
      "concurrent registers commit only one sale when the two together exceed item cap")

moved = seed("POS19-MOVED", 0)
page, key = register(fx, "POS19-MOVED", 1)
# Change fixture classification after building the cart; checkout must resolve the live rule.
db(f"UPDATE T_items SET category='POS19-OTHER' WHERE item_id={moved}")
sale(fx, page, key)
check(stock(moved) == "0.000" and fx["sales_count"]() == 3,
      "live category change falls back to general block at checkout")

completed = int(db("SELECT MIN(sale_id) FROM T_sales WHERE sale_status=0")[0][0])
original = db(f"SELECT sale_time,sale_status FROM T_sales WHERE sale_id={completed}")
for path, fields in [(f"sales/save/{completed}", {"date": "2020-01-02 03:04:05"}),
                     (f"sales/delete/{completed}", {})]:
    try:
        post(path, fields, request("sales"))
    except HTTPError as exc:
        check(exc.code == 409, "completed sale rejects legacy edit: " + path)
    else:
        raise AssertionError("completed sale was not protected: " + path)
check(db(f"SELECT sale_time,sale_status FROM T_sales WHERE sale_id={completed}") == original
      and stock(item) == "-3.000", "protected actions do not change posted date, status, or stock")
print("POS-19 scoped policy acceptance PASS")
