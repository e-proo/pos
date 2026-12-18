#!/usr/bin/env python3
"""Stock deficit tracking and alert acceptance; only a disposable local POS database."""
from pathlib import Path
from runpy import run_path
from subprocess import PIPE, Popen
from urllib.error import HTTPError

helpers = run_path(str(Path(__file__).with_name("pos-phase1.py")))
db, check, request, post, json_ok, fdata, os, re, cash = (
    helpers[k] for k in ("db", "check", "request", "post", "json_ok", "fdata", "os", "re", "cash")
)
site = helpers["urlsplit"](helpers["base"])
schema = helpers["schema"]
check(site.scheme == "http" and site.hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"(?:os)?pos[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-20 loopback synthetic database")
check(db("SELECT COUNT(*) FROM T_inventory_deficit_periods") == [["0"]], "POS-20 new period fixture")

def status(callback, expected, label):
    try:
        callback()
    except HTTPError as error:
        check(error.code == expected, label, error.code)
    else:
        check(False, label)

creds = {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
         "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}
periods_path = "items/inventoryDeficitPeriods"
settings_path = "items/inventoryDeficitSettings"
alert_path = periods_path + "?scope=alerts"
check('id="inventory-deficit-periods"' not in request(periods_path), "POS-20 anonymous access denied")
post("login", creds, request("login"))
page = request("config")
locale = fdata(page, "locale_config_form")
locale.update({"language": "ar-EG:arabic", "number_locale": "en_US", "currency_symbol": "ر.ي",
               "currency_code": "YER", "timezone": "Asia/Aden", "dateformat": "Y-m-d",
               "timeformat": "H:i:s", "currency_decimals": "2", "tax_decimals": "2",
               "quantity_decimals": "3", "cash_decimals": "2", "country_codes": "YE",
               "payment_reference_code_min": "3", "payment_reference_code_max": "40"})
locale.pop("date_or_time_format", None)
json_ok(post("config/saveLocale", locale, page), "POS-20 Arabic fixture")

location = int(db("SELECT location_id FROM T_stock_locations WHERE deleted=0 ORDER BY location_id LIMIT 1")[0][0])
item = int(json_ok(post("items/save", {
    "name": "POS20-MILK", "category": "QA", "item_number": "POS20-MILK", "description": "",
    "tax_names[]": [""], "tax_percents[]": [""], "receiving_quantity": 1, "qty_per_pack": 1,
    "unit_price": 200, "cost_price": 150, "reorder_level": 0, "pack_name": "piece",
    f"quantity_{location}": 0,
}, request("items")), "POS-20 stock-zero synthetic item")["id"])

def quantities(loc=location):
    return db(f"SELECT quantity FROM T_item_quantities WHERE item_id={item} AND location_id={loc}")

def periods(loc=location):
    return db(f"SELECT id,opening_quantity,closing_quantity,closed_at IS NULL FROM T_inventory_deficit_periods "
              f"WHERE item_id={item} AND location_id={loc} ORDER BY id")

def key(page, field):
    return re.search(fr'name="{field}" value="([0-9a-f]{{32}})"', page)[1]

def sale(qty):
    p = post("sales/changeMode", {"mode": "sale"}, request("sales"))
    for _ in range(qty):
        p = post("sales/add", {"item": "POS20-MILK"}, p)
    p = post("sales/addPayment", {"payment_type": cash, "amount_tendered": qty * 200, "complete_after_payment": "0"}, p)
    payload = {"inventory_request_key": key(p, "inventory_request_key")}
    return post("sales/complete", payload, p), payload

def receive(qty):
    p = post("receivings/add", {"item": "POS20-MILK"}, request("receivings"))
    line = re.search(r'id="cart_(\d+)"', p)[1]
    p = post("receivings/editItem/" + line, {"description": "", "serialnumber": "",
             "quantity": str(qty), "price": "150", "receiving_quantity": "1", "discount": "0",
             "discount_type": "0"}, p)
    return post("receivings/complete", {"receiving_request_key": key(p, "receiving_request_key"),
                                       "payment_type": cash}, p)

check("POS20-MILK" in sale(5)[0] and quantities() == [["-5.000"]], "POS-20 crossing from 0 to -5 through Sales")
old = int(periods()[0][0])
tag = f'data-period="{old}"'
check(len(periods()) == 1 and periods()[0][1:] == ["-5.000", "NULL", "1"]
      and db(f"SELECT started_at IS NOT NULL FROM T_inventory_deficit_periods WHERE id={old}") == [["1"]],
      "POS-20 one open period with actual crossing timestamp")
s = request(periods_path)
check(tag in s and "فترات المخزون السالب" in s, "POS-20 Arabic report shows active period")
check(tag not in request(alert_path), "POS-20 owner defaults to no alerts")
settings = request(settings_path)
status(lambda: post(settings_path, {"due_minutes": 10, "escalation_minutes": 10, "revision": 0}, settings),
       422, "POS-20 rejects escalation at the first-alert threshold")
post(settings_path, {"due_minutes": 10, "escalation_minutes": 20, "revision": 0}, settings)
status(lambda: post(settings_path, {"due_minutes": 15, "escalation_minutes": 20, "revision": 0}, settings),
       409, "POS-20 stale settings write rejected")
check(db("SELECT revision,employee_id,due_minutes,escalation_minutes FROM T_inventory_deficit_settings_audit")
      == [["1", "1", "10", "20"]], "POS-20 owner threshold audit recorded once")

detail = f"items/inventoryDeficitPeriod/{old}"
note = f"items/inventoryDeficitNote/{old}"
post(note, {"reason": "POS20-REASON <b>safe</b>", "note": "POS20-NOTE & content"}, request(detail))
p = request(detail)
check("POS20-REASON &lt;b&gt;safe&lt;/b&gt;" in p and "POS20-NOTE &amp; content" in p and "POS " in p,
      "POS-20 reason and note escaped; employee and recent dispatch shown through history")
check(db(f"SELECT employee_id FROM T_inventory_deficit_notes WHERE period_id={old}") == [["1"]],
      "POS-20 note attributed to authenticated employee")
check("RECV " in receive(3) and quantities() == [["-2.000"]] and len(periods()) == 1 and periods()[0][-1] == "1",
      "POS-20 partial receiving does not close or restart period")
check("RECV " in request(detail), "POS-20 recent inbound movement visible")

def backdate(minutes):
    db(f"UPDATE T_inventory_deficit_periods SET started_at=UTC_TIMESTAMP(6)-INTERVAL {minutes} MINUTE WHERE id={old}")

backdate(9)
check(tag not in request(alert_path), "POS-20 alert absent just below threshold")
backdate(10)
p = request(alert_path)
check(tag in p and 'name="stage" value="1"' in p, "POS-20 initial alert appears at exact threshold")
ack = f"items/inventoryDeficitAck/{old}"
status(lambda: post(ack, {"stage": 2}, p), 409, "POS-20 cannot acknowledge a future escalation")
post(ack, {"stage": 1}, p)
reconnect = run_path(str(Path(__file__).with_name("pos-phase1.py")))
reconnect["post"]("login", creds, reconnect["request"]("login"))
check(tag not in reconnect["request"](alert_path), "POS-20 acknowledgement persists after reconnect")
reconnect["post"](ack, {"stage": 1}, reconnect["request"](detail))
check(db(f"SELECT stage,employee_id FROM T_inventory_deficit_ack WHERE period_id={old}") == [["1", "1"]],
      "POS-20 retry of acknowledgement is idempotent")
backdate(20)
escalation = request(alert_path)
check(tag in escalation and 'name="stage" value="2"' in escalation, "POS-20 exactly one escalation due at threshold")
post(ack, {"stage": 2}, escalation)
check(tag not in request(alert_path) and db(f"SELECT stage FROM T_inventory_deficit_ack WHERE period_id={old} ORDER BY stage")
      == [["1"], ["2"]], "POS-20 escalation acknowledged once without repeating initial alert")
check("RECV " in receive(2) and quantities() == [["0.000"]] and periods()[0][-2:] == ["0.000", "0"],
      "POS-20 crossing to zero closes first deficit period")
check(tag in request(periods_path + "?scope=closed") and "POS20-REASON" in request(detail),
      "POS-20 closed period and notes preserved in history")
receipt, payload = sale(1)
check("POS20-MILK" in receipt and quantities() == [["-1.000"]] and len(periods()) == 2,
      "POS-20 renewed deficit opens distinct period")
post("sales/complete", payload, request("sales"))
check(len(periods()) == 2 and quantities() == [["-1.000"]], "POS-20 receipt replay does not open another period")

# In synthetic fixtures only, exercise two independent DB sessions against the
# same stock row to make the zero/reopen interleaving deterministic.
where = f"WHERE item_id={item} AND location_id={location}"
prefix = helpers["prefix"]
cli = [helpers["db_cli"], "-N", "-B", "--unbuffered"]
with Popen(cli + ["-e", f"START TRANSACTION; UPDATE {prefix}item_quantities SET quantity=quantity+1 {where}; "
                        "SELECT 'stock-locked'; DO SLEEP(1); COMMIT;"], stdout=PIPE, text=True) as lock:
    check(lock.stdout.readline().strip() == "stock-locked", "POS-20 first connection locked zero crossing")
    db(f"UPDATE T_item_quantities SET quantity=quantity-1 {where}")
    check(lock.wait(timeout=10) == 0, "POS-20 closing writer committed")
check(quantities() == [["-1.000"]] and len(periods()) == 3 and [row[-1] for row in periods()] == ["0", "0", "1"],
      "POS-20 concurrent close/reopen leaves one open period and no lost quantity")
db(f"START TRANSACTION; UPDATE T_item_quantities SET quantity=0 {where}; ROLLBACK;")
check(quantities() == [["-1.000"]] and periods()[-1][-1] == "1", "POS-20 rollback preserves history and stock together")

db("INSERT INTO T_stock_locations (location_name,deleted) VALUES ('POS20-HIDDEN',0)")
other = int(db("SELECT location_id FROM T_stock_locations WHERE location_name='POS20-HIDDEN'")[0][0])
db(f"INSERT INTO T_item_quantities (item_id,location_id,quantity) VALUES ({item},{other},-5)")
hidden = periods(other)[0][0]
status(lambda: request(periods_path + f"?location={other}"), 403, "POS-20 explicit unauthorized site filter")
status(lambda: request(f"items/inventoryDeficitPeriod/{hidden}"), 404, "POS-20 unauthorized period unreadable")
status(lambda: post(f"items/inventoryDeficitNote/{hidden}", {"reason": "hidden", "note": ""}, request(detail)),
       404, "POS-20 unauthorized period cannot receive a note")
check("POS20-HIDDEN" not in request(periods_path) and quantities() == [["-1.000"]],
      "POS-20 hidden site quantity and period do not bleed across locations")

db("INSERT INTO T_people(first_name,last_name,phone_number,email,address_1,address_2,city,state,zip,country,comments)"
   " VALUES('POS20','Viewer','','','','','','','','','');"
   "INSERT INTO T_employees(username,password,person_id,deleted,hash_version)"
   " SELECT 'pos20viewer',e.password,p.person_id,0,e.hash_version FROM T_employees e CROSS JOIN T_people p"
   " WHERE e.person_id=1 AND p.first_name='POS20' AND p.last_name='Viewer';"
   "INSERT INTO T_grants(permission_id,person_id) SELECT permission_id,person_id FROM "
   " (SELECT 'items' AS permission_id UNION ALL SELECT 'items_stock') perms CROSS JOIN T_employees"
   " WHERE T_employees.username='pos20viewer';")
viewer = run_path(str(Path(__file__).with_name("pos-phase1.py")))
viewer["post"]("login", creds | {"username": "pos20viewer"}, viewer["request"]("login"))
view = viewer["request"](detail)
check("POS20-MILK" in view and "POS20-NOTE" not in view and "deficit-note" not in view,
      "POS-20 permitted inventory clerk reads period but cannot see manager notes")
status(lambda: viewer["request"](alert_path), 403, "POS-20 alerts require inventory-report grant")
status(lambda: viewer["request"](settings_path), 403, "POS-20 settings require owner admin")
status(lambda: viewer["post"](note, {"reason": "denied", "note": "denied"}, viewer["request"]("items")),
       403, "POS-20 inventory clerk cannot write follow-up")
check(db(f"SELECT COUNT(*) FROM T_inventory_deficit_notes WHERE period_id={old}") == [["1"]],
      "POS-20 invalid access produced no note")

if binary := os.environ.get("POS_CHROMIUM_EXECUTABLE"):
    from playwright.sync_api import sync_playwright

    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=binary, args=["--no-zygote", "--disable-dev-shm-usage"])
        ctx = browser.new_context(**pw.devices["Pixel 7"], service_workers="block")
        ctx.route("**/*", lambda route: route.continue_() if route.request.url.startswith(helpers["base"] + "/") else route.abort())
        pg = ctx.new_page()
        pg.goto(helpers["base"] + "/login")
        pg.locator("#input-username").fill(creds["username"])
        pg.locator("input[name=password]").fill(creds["password"])
        with pg.expect_response(lambda response: response.url == helpers["base"] + "/login" and response.request.method == "POST"):
            pg.locator("button[type=submit],input[type=submit]").first.click()
        pg.goto(helpers["base"] + "/items/negativeStock")
        pg.get_by_role("link", name="فترات المخزون السالب", exact=True).click()
        report = pg.locator("#inventory-deficit-periods")
        report.wait_for(state="visible")
        check(report.get_attribute("dir") == "rtl" and report.locator("tbody tr").count() == 1,
              "POS-20 Chromium mobile: Arabic periods reached through negative-stock page")
        report.get_by_role("link", name="POS20-MILK", exact=True).click()
        pg.locator("#inventory-deficit-period").wait_for(state="visible")
        check(pg.locator("#deficit-reason").is_visible(), "POS-20 Chromium mobile: manager follow-up is reachable")
        browser.close()
