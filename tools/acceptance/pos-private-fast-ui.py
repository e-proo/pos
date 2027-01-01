"""Private fast-application lab: real shift admission and post-update sale. Disposable CI only."""
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import urlsplit
from decimal import Decimal

root = Path(os.environ["POS49_FIXTURE_ROOT"])
url = os.environ["POS49_FIXTURE_HTTP"]
database = os.environ["POS49_FIXTURE_DB"]
assert os.environ.get("GITHUB_ACTIONS") == "true" and os.name == "nt"
assert str(root) == "C:\\POSLab" + os.environ["GITHUB_RUN_ID"]
assert urlsplit(url).hostname == "127.0.0.1" and urlsplit(url).port == 18091
state = json.loads((root / "control" / "installed.json").read_text(encoding="utf-8"))
mode = sys.argv[1] if len(sys.argv) > 1 else "sale"
assert mode in ("open", "close", "sale", "schema-open", "schema-close", "schema-sale")
assert re.fullmatch(r"pos_candidate_[a-f0-9]{12}" if mode == "schema-sale" else r"pos_initial_[a-f0-9]{12}", database)
expected = int(os.environ["POS_PRIVATE_FIXTURE_SEQUENCE"])
assert expected > 0 and state["sequence"] == expected and state["database"] == database
os.environ["POS_URL"] = url
spec = importlib.util.spec_from_file_location("phase1", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

def db(q):
    assert q.lstrip().upper().startswith("SELECT "), "read-only SQL assertions"
    command = [str(root / "runtime" / "mariadb" / "bin" / "mariadb.exe"),
               "--defaults-file=" + str(root / "config" / "admin" / "root-client.ini"),
               "--database=" + database, "--batch", "--skip-column-names", "--execute=" + q.replace("T_", "ospos_")]
    return [line.split("\t") for line in subprocess.check_output(command, encoding="utf-8").splitlines()]
h.db = db
assert db("SELECT DATABASE()") == [[database]]
assert db("SELECT COUNT(*) FROM T_sales") == [["1" if mode in ("schema-close", "schema-sale") else "0"]]
loc = db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0]
login = h.request("login")
auth = h.post("login", {"username": "admin", "password": "Fixture-Admin-Only-2026!"}, login)
assert 'id="login-form"' not in auth
def drawer_act(action, fields):
    return h.post("cash_drawers/" + action, fields, h.request("cash_drawers"))

if mode in ("open", "schema-open"):
    assert db("SELECT COUNT(*) FROM T_pos_cash_drawers") == [["0"]]
    drawer_act("configure", {"name":"POS49 fixture drawer","employee_id":1,"sale_default":"1"})
    drawer = db("SELECT id FROM T_pos_cash_drawers")[0][0]
    drawer_act("open", {"drawer_id":drawer,"opening_cash":"0"})
    assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["1"]]
    if mode == "schema-open":
        # Populate the previous real application before taking its snapshot. This
        # fixture is a fixed-price package, not an artificial SQL seed or a new sale
        # masquerading as the historic row.
        profile = {"base_code": "piece", "revision": 0, "purchase_key": "u1", "units": [
            {"key": "u1", "label": "Carton", "factor": "10", "sale_price": "900", "barcode": "000000094002"}
        ]}
        h.json_ok(h.post("items/save", {"name": "POS schema fixture", "category": "Fixture",
                    "item_number": "000000094001", "description": "", "tax_names[]": [""], "tax_percents[]": [""],
                    "receiving_quantity": "1", "qty_per_pack": "1", "unit_price": "100", "cost_price": "60",
                    "reorder_level": "0", "pack_name": "piece", f"quantity_{loc}": "20",
                    "unit_profile_json": json.dumps(profile)}, h.request("items")), "created fixed package before migration")
        page = h.post("sales/add", {"item": "000000094002"}, h.request("sales"))
        form = h.fdata(page, "buttons_form")
        form.update({"checkout_amount": "900", "checkout_method": "cash", "checkout_intent": "pay"})
        h.post("sales/complete", form, page)
        assert db("SELECT COUNT(*) FROM T_sales") == [["1"]]
        assert db("SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items") == [["u1", "1.000", "10.000", "900.00"]]
        assert Decimal(db("SELECT SUM(payment_amount-cash_refund) FROM T_sales_payments")[0][0]) == Decimal("900")
        assert Decimal(db("SELECT quantity FROM T_item_quantities q JOIN T_items i USING(item_id) WHERE i.item_number='000000094001'")[0][0]) == Decimal("10")
    print("PASS real open fixture cash shift and, in schema mode, populated historical package sale.")
    sys.exit(0)
if mode in ("close", "schema-close"):
    sid, version = db("SELECT id,version FROM T_pos_cash_shifts WHERE closed_at IS NULL")[0]
    drawer_act("close", {"shift_id":sid,"version":version,"counted_cash":"900" if mode == "schema-close" else "0","counted_bank":"0","counted_check":"0"})
    assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
    print("PASS fixture shift closed before maintenance.")
    sys.exit(0)
if mode == "schema-sale":
    assert Decimal(db("SELECT quantity FROM T_item_quantities q JOIN T_items i USING(item_id) WHERE i.item_number='000000094001'")[0][0]) == Decimal("10")
    assert db("SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items") == [["u1", "1.000", "10.000", "900.00"]]
    item = db("SELECT item_id FROM T_items WHERE item_number='000000094001'")[0][0]
    assert re.fullmatch(r"[0-9]+", item)
    anchor = db("SELECT sale_price_base FROM T_pos_item_unit_price_anchors WHERE item_id=" + item + " AND unit_key='u1'")
    assert len(anchor) == 1 and Decimal(anchor[0][0]) == Decimal("100")
    assert db("SELECT COUNT(*) FROM T_pos_sale_unit_price_anchors") == [["0"]]
    drawer = db("SELECT id FROM T_pos_cash_drawers")[0][0]
    drawer_act("open", {"drawer_id": drawer, "opening_cash": "0"})
    page = h.post("sales/add", {"item": "000000094002"}, h.request("sales"))
    form = h.fdata(page, "buttons_form")
    form.update({"checkout_amount": "900", "checkout_method": "cash", "checkout_intent": "pay"})
    h.post("sales/complete", form, page)
    assert db("SELECT COUNT(*) FROM T_sales") == [["2"]]
    assert db("SELECT unit_key,quantity_purchased,base_quantity,item_unit_price FROM T_sales_items ORDER BY sale_id,line") == [["u1", "1.000", "10.000", "900.00"]] * 2
    assert Decimal(db("SELECT SUM(payment_amount-cash_refund) FROM T_sales_payments")[0][0]) == Decimal("1800")
    assert Decimal(db("SELECT quantity FROM T_item_quantities q JOIN T_items i USING(item_id) WHERE i.item_number='000000094001'")[0][0]) == Decimal("0")
    assert db("SELECT COUNT(*) FROM T_pos_sale_unit_price_anchors") == [["1"]]
    after = db("SELECT unit_price_base FROM T_pos_sale_unit_price_anchors WHERE sale_id=(SELECT MAX(sale_id) FROM T_sales)")
    assert len(after) == 1 and Decimal(after[0][0]) == Decimal("100")
    sid, version = db("SELECT id,version FROM T_pos_cash_shifts WHERE closed_at IS NULL")[0]
    assert Decimal(db("SELECT SUM(amount) FROM T_pos_cash_movements WHERE shift_id="+sid+" AND channel='cash'")[0][0]) == Decimal("900")
    drawer_act("close", {"shift_id": sid, "version": version, "counted_cash": "900", "counted_bank": "0", "counted_check": "0"})
    assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
    print("PASS post-schema sale: preserved fixed package anchor and historical sale, new exact snapshot and stock 10 to 0.")
    sys.exit(0)

drawer = db("SELECT id FROM T_pos_cash_drawers")[0][0]
drawer_act("open", {"drawer_id":drawer,"opening_cash":"0"})
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["1"]]
barcode = "2000000000015"
h.json_ok(h.post("items/save", {"name":"POS49 Fixture milk","category":"Fixture","item_number":barcode,"description":"",
                               "tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,
                               "unit_price":200,"cost_price":150,"reorder_level":0,"pack_name":"piece",f"quantity_{loc}":5},
                  h.request("items")), "created fixture item after commit")
page = h.post("sales/add", {"item":barcode}, h.request("sales"))
form = h.fdata(page, "buttons_form")
form.update({"checkout_amount":"200","checkout_method":"cash","checkout_intent":"pay"})
h.post("sales/complete", form, page)
assert db("SELECT COUNT(*) FROM T_sales") == [["1"]]
assert Decimal(db("SELECT SUM(payment_amount-cash_refund) FROM T_sales_payments")[0][0]) == Decimal("200")
assert Decimal(db("SELECT q.quantity FROM T_items i JOIN T_item_quantities q USING(item_id) WHERE i.item_number='"+barcode+"'")[0][0]) == Decimal("4")
sid, version = db("SELECT id,version FROM T_pos_cash_shifts WHERE closed_at IS NULL")[0]
assert Decimal(db("SELECT SUM(amount) FROM T_pos_cash_movements WHERE shift_id="+sid+" AND channel='cash'")[0][0]) == Decimal("200")
drawer_act("close", {"shift_id":sid,"version":version,"counted_cash":"200","counted_bank":"0","counted_check":"0"})
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
print("PASS real post-commit sale: one sale, 200 cash, stock 5 to 4, closed shift reconciled.")
