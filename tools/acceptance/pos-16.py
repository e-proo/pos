#!/usr/bin/env python3
"""POS-16 HTTP acceptance: run against a disposable, migrated localhost fixture."""
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

fixtures = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, db, schema, check, request, post, fdata, json_ok = (
    fixtures[k] for k in ("base", "db", "schema", "check", "request", "post", "fdata", "json_ok")
)
os, re, urlsplit = (fixtures[k] for k in ("os", "re", "urlsplit"))
check(urlsplit(base).scheme == "http" and urlsplit(base).hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"(?:os)?pos[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-16 exact disposable database and local app")
check(db("SELECT COUNT(*) FROM T_items WHERE item_number LIKE 'POS16-%'") == [["0"]],
      "POS-16 synthetic fixture is not installed")
report = "items/negativeStock"
check('id="negative-stock-report"' not in request(report), "POS-16 anonymous cannot read report")
post("login", {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
               "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}, request("login"))

page = request("config")
settings = fdata(page, "locale_config_form")
settings.update({"language": "ar-EG:arabic", "number_locale": "en_US", "currency_symbol": "ر.ي",
                 "currency_code": "YER", "timezone": "Asia/Aden", "dateformat": "Y-m-d",
                 "timeformat": "H:i:s", "currency_decimals": "0", "tax_decimals": "2",
                 "quantity_decimals": "0", "cash_decimals": "0", "country_codes": "YE",
                 "payment_reference_code_min": "3", "payment_reference_code_max": "40"})
settings.pop("date_or_time_format", None)
json_ok(post("config/saveLocale", settings, page), "POS-16 fixture Arabic")

db("INSERT INTO T_stock_locations (location_name,deleted) VALUES ('POS16-Allowed',0),('POS16-Hidden',0),('POS16-Deleted',1);"
   "INSERT INTO T_permissions (permission_id,module_id,location_id)"
   " SELECT 'items_pos16_allowed','items',location_id FROM T_stock_locations WHERE location_name='POS16-Allowed';"
   "INSERT INTO T_grants (permission_id,person_id) VALUES ('items_pos16_allowed',1);")
locations = {name: int(key) for key, name in db("SELECT location_id,location_name FROM T_stock_locations WHERE location_name LIKE 'POS16-%'")}
allowed, hidden, deleted = (locations[name] for name in ("POS16-Allowed", "POS16-Hidden", "POS16-Deleted"))
items = {}
for suffix, name, stock_type in (("A", "deficit", 0), ("Z", "zero", 0),
                                 ("S", "service", 1), ("P", "positive", 0)):
    items[suffix] = int(json_ok(post("items/save", {
        "name": f"POS16 {name}", "category": "test", "item_number": f"POS16-{suffix}",
        "description": "", "tax_names[]": [""], "tax_percents[]": [""], "receiving_quantity": 1,
        "qty_per_pack": 1, "unit_price": 2, "cost_price": 1, "reorder_level": 0,
        "pack_name": "kg", "quantity_1": 0, f"quantity_{allowed}": 0, "stock_type": stock_type,
    }, request("items")), f"POS-16 seed {name}")["id"])
main, zero, service, positive = (items[name] for name in ("A", "Z", "S", "P"))
db("INSERT INTO T_item_quantities (item_id,location_id,quantity) VALUES "
   f"({main},1,-0.125),({main},{allowed},-2),({main},{hidden},-99),({main},{deleted},-88),"
   f"({zero},1,0),({positive},1,2),({service},1,-9) ON DUPLICATE KEY UPDATE quantity=VALUES(quantity);")
db("INSERT INTO T_inventory (trans_items,trans_user,trans_date,trans_comment,trans_inventory,trans_location) VALUES "
   f"({main},1,'2026-01-01 01:00:00','POS16 history & <b>escaped</b>',1,1),"
   f"({main},1,'2026-01-02 01:00:00','POS16 out',-1.125,1),"
   f"({main},1,'2026-01-03 01:00:00','POS16 hidden movement',-99,{hidden});")

def snapshot():
    return db("CHECKSUM TABLE T_items, T_stock_locations, T_item_quantities, T_inventory, T_permissions, T_grants")

def forbidden(path):
    try:
        request(path)
    except HTTPError as error:
        check(error.code == 403, f"POS-16 denied requested location: {path}")
    else:
        check(False, f"POS-16 expected 403: {path}")

before = snapshot()
check(report in fixtures["unescape"](request("items")), "POS-16 inventory menu links to negative stock list")
listing = request(report)
check('dir="rtl" id="negative-stock-report"' in listing and "الأرصدة السالبة" in listing
      and listing.count("<bdi>POS16-A</bdi>") == 2 and "-0.125" in listing and "-2.000" in listing and ">kg<" in listing,
      "POS-16 Arabic RTL, exact fractional balance and one row per location")
check(all(marker not in listing for marker in ["POS16-Z", "POS16-S", "POS16-P", "POS16-Hidden",
                                                "POS16-Deleted", "-99.000", "-88.000", "2026-01-03"]),
      "POS-16 excludes zero, positive, services, deleted and unauthorized locations")
check("2026-01-01" in listing and "2026-01-02" in listing, "POS-16 last addition and deduction are visible")
filtered = request(f"{report}?location={allowed}")
check(filtered.count("<bdi>POS16-A</bdi>") == 1 and "-2.000" in filtered and "-0.125" not in filtered,
      "POS-16 exact permitted location filter")
history_path = f"items/negativeStockHistory/{main}/1"
history = request(history_path)
check("POS16 history &amp; &lt;b&gt;escaped&lt;/b&gt;" in history and "POS16 out" in history
      and "POS16 hidden movement" not in history,
      "POS-16 history is escaped, read-only and scoped to one item-location pair")
forbidden(f"{report}?location={hidden}")
forbidden(f"{report}?location={deleted}")
forbidden(f"{report}?location%5B%5D=1")
forbidden(f"items/negativeStockHistory/{main}/{hidden}")
check(before == snapshot(), "POS-16 GET operations left tracked tables unchanged")
db(f"UPDATE T_item_quantities SET quantity=0 WHERE item_id={main} AND location_id={allowed}")
check("<bdi>POS16-A</bdi>" not in request(f"{report}?location={allowed}"), "POS-16 row disappears at zero")
db(f"UPDATE T_item_quantities SET quantity=-2 WHERE item_id={main} AND location_id={allowed}")
check("<bdi>POS16-A</bdi>" in request(f"{report}?location={allowed}"), "POS-16 row returns when balance is negative")

if browser_path := os.environ.get("POS_CHROMIUM_EXECUTABLE"):
    from playwright.sync_api import sync_playwright

    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=browser_path, args=["--no-zygote", "--disable-dev-shm-usage"])
        context = browser.new_context(**pw.devices["Pixel 7"], service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        page.goto(base + "/login")
        page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
        page.locator("input[name=password]").fill(os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
        with page.expect_response(lambda r: r.url == base + "/login" and r.request.method == "POST"):
            page.locator("button[type=submit],input[type=submit]").first.click()
        check(page.goto(base + "/items").ok, "POS-16 authenticated mobile opens inventory")
        page.get_by_role("link", name="الأرصدة السالبة", exact=True).click()
        section = page.locator("#negative-stock-report")
        check(section.get_attribute("dir") == "rtl"
              and section.locator("tbody tr").filter(has_text="POS16-A").count() == 2,
              "POS-16 Chromium mobile: Arabic report and two location rows")
        section.get_by_role("link", name="سجل حركات المخزون", exact=True).first.click()
        page.locator("#negative-stock-history").wait_for(state="visible", timeout=10000)
        check(page.locator("#negative-stock-history").count() == 1,
              "POS-16 Chromium opens permitted movement history from inventory report")
        browser.close()
