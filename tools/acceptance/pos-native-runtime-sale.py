"""Disposable Windows POS-55: actual sale and cash reconciliation before/after runtime-only upgrade."""
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import urlsplit
from decimal import Decimal

root = Path(os.environ["POS55_FIXTURE_ROOT"])
assert os.environ.get("GITHUB_ACTIONS") == "true" and os.name == "nt"
assert str(root) == "C:\\POSLabMgr" + os.environ["GITHUB_RUN_ID"]
state = json.loads((root / "control" / "installed.json").read_text(encoding="utf-8"))
database = state["database"]
url = state["url"]
assert urlsplit(url).hostname == "127.0.0.1" and urlsplit(url).port == 18091
assert re.fullmatch(r"pos_(?:initial|candidate)_[a-f0-9]{12}", database)
assert state["sequence"] == 2
mode = sys.argv[1]
assert mode in ("before", "after", "apache-after", "engine-after")
expected = {"before": 0, "after": 1, "apache-after": 2, "engine-after": 3}[mode]
os.environ["POS_URL"] = url
spec = importlib.util.spec_from_file_location("phase1", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

def db(q):
    assert q.lstrip().upper().startswith("SELECT ")
    command = [str(root / "runtime" / "mariadb" / "bin" / "mariadb.exe"),
               "--defaults-file=" + str(root / "config" / "admin" / "root-client.ini"),
               "--database=" + database, "--batch", "--skip-column-names",
               "--execute=" + q.replace("T_", "ospos_")]
    return [line.split("\t") for line in subprocess.check_output(command, encoding="utf-8").splitlines()]
h.db = db
assert db("SELECT COUNT(*) FROM T_sales") == [[str(expected)]]
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
loc = db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0]
auth = h.post("login", {"username":"admin", "password":"Fixture-Admin-Only-2026!"}, h.request("login"))
assert 'id="login-form"' not in auth
def drawer_act(action, fields):
    return h.post("cash_drawers/" + action, fields, h.request("cash_drawers"))
barcode = "2000000000053"
if mode == "before":
    assert db("SELECT COUNT(*) FROM T_pos_cash_drawers") == [["0"]]
    drawer_act("configure", {"name":"POS55 fixture drawer", "employee_id":1, "sale_default":"1"})
    h.json_ok(h.post("items/save", {"name":"POS55 Fixture milk","category":"Fixture","item_number":barcode,
               "description":"","tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,
               "unit_price":200,"cost_price":150,"reorder_level":0,"pack_name":"piece",f"quantity_{loc}":5}, h.request("items")),
               "runtime fixture item")
drawer = db("SELECT id FROM T_pos_cash_drawers")[0][0]
drawer_act("open", {"drawer_id":drawer,"opening_cash":"0"})
page = h.post("sales/add", {"item":barcode}, h.request("sales"))
form = h.fdata(page, "buttons_form")
form.update({"checkout_amount":"200","checkout_method":"cash","checkout_intent":"pay"})
h.post("sales/complete", form, page)
assert db("SELECT COUNT(*) FROM T_sales") == [[str(expected + 1)]]
assert Decimal(db("SELECT SUM(payment_amount-cash_refund) FROM T_sales_payments")[0][0]) == Decimal(200 * (expected + 1))
assert Decimal(db("SELECT q.quantity FROM T_items i JOIN T_item_quantities q USING(item_id) WHERE i.item_number='"+barcode+"'")[0][0]) == Decimal(4 - expected)
sid, version = db("SELECT id,version FROM T_pos_cash_shifts WHERE closed_at IS NULL")[0]
assert Decimal(db("SELECT SUM(amount) FROM T_pos_cash_movements WHERE shift_id="+sid+" AND channel='cash'")[0][0]) == Decimal("200")
drawer_act("close", {"shift_id":sid,"version":version,"counted_cash":"200","counted_bank":"0","counted_check":"0"})
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
print(f"PASS actual runtime {mode} sale, {expected+1} sales, {200*(expected+1)} cash, stock {4-expected}, closed shift reconciled.")
