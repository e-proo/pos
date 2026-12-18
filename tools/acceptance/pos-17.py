#!/usr/bin/env python3
"""POS-17 local HTTP acceptance; use only a new synthetic MariaDB database."""
import re
from pathlib import Path
from runpy import run_path

ctx = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db, check, request, post, json_ok = [
    ctx[name] for name in ("base", "schema", "db", "check", "request", "post", "json_ok")
]
check(re.fullmatch(r"http://(?:127\.0\.0\.1|localhost):[0-9]+", base)
      and re.fullmatch(r"pos[a-z0-9_]*acceptance[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-17 explicit isolated loopback database")
check(db("SELECT COUNT(*) FROM T_receivings") == [["0"]]
      and db("SELECT COUNT(*) FROM T_items") == [["0"]], "POS-17 clean synthetic fixture")
login = request("login")
post("login", {"username": "admin", "password": "pointofsale"}, login)
page = request("items")
item = json_ok(post("items/save", {
    "name": "TEST-P17 BOX", "item_number": "2000000000177", "category": "TEST-P17",
    "description": "", "tax_names[]": [""], "tax_percents[]": [""],
    "receiving_quantity": 30, "qty_per_pack": 1, "unit_price": 400, "cost_price": 300,
    "reorder_level": 0, "pack_name": "piece", "quantity_1": 0
}, page), "POS-17 box fixture")
item_id = int(item["id"])
db(f"UPDATE T_item_quantities SET quantity=-5 WHERE item_id={item_id} AND location_id=1")
page = post("receivings/add", {"item": "2000000000177"}, request("receivings"))
key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
receipt = post("receivings/complete", {"receiving_request_key": key, "payment_type": "Cash"}, page)
assert "RECV 1" in receipt, "POS-17 receipt missing from initial completion"
retry = post("receivings/complete", {"receiving_request_key": key, "payment_type": "Cash"}, receipt)
check("RECV 1" in retry and db("SELECT COUNT(*) FROM T_receivings") == [["1"]],
      "POS-17 same HTTP request returns the original receipt, with no supplier required")
check(db(f"SELECT quantity FROM T_item_quantities WHERE item_id={item_id} AND location_id=1") == [["25.000"]]
      and db("SELECT trans_inventory FROM T_inventory WHERE trans_comment='RECV 1'") == [["30.000"]],
      "POS-17 box adds 30 once; deficit -5 becomes 25")
page = post("receivings/add", {"item": "2000000000177"}, request("receivings"))
new_key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
blocked = post("receivings/complete", {"receiving_request_key": key, "payment_type": "Cash"}, page)
check(new_key != key and new_key in blocked and db("SELECT COUNT(*) FROM T_receivings") == [["1"]],
      "POS-17 previous request key cannot consume a newer cart")
