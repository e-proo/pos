#!/usr/bin/env python3
"""Run after POS-12 on a disposable fixture, then against its separate restore."""
import json
import os
import re
import sys
from datetime import date, timedelta
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright

helpers = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db, check, request, post, json_ok, report, money, paid, stock = (
    helpers[k] for k in ("base", "schema", "db", "check", "request", "post",
                         "json_ok", "report", "money", "paid", "stock")
)
mode = sys.argv[1] if len(sys.argv) == 2 else ""
check(mode in {"capture", "restore"} and urlsplit(base).scheme == "http"
      and urlsplit(base).hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"pos[a-z0-9_]*acceptance[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-13 disposable database and loopback app")
evidence = Path(os.environ["POS13_TMP"]) / "app-evidence.json"
today, sold, first = db("SELECT DATE(c.received_at),DATE(r.opened_at),r.customer_id "
                        "FROM T_customer_receivables r JOIN T_customer_collection_receipts c USING(sale_id) "
                        "WHERE c.receipt_id=1")[0]
first = int(first)
next_date = (date.fromisoformat(today) + timedelta(days=7)).isoformat()
check(sold < today, "POS-13 separate sale and collection business dates")
credentials = {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
               "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}
check("login-form" not in post("login", credentials, request("login")),
      "POS-13 HTTP login succeeded")

def invoice(customer, number, due):
    page = post("sales/changeMode", {"mode": "sale_invoice"}, request("sales"))
    page = post("sales/selectCustomer", {"customer": customer}, page)
    page = post("sales/add", {"item": "2000000000015"}, page)
    post("sales/setInvoiceNumber", {"sales_invoice_number": number}, page)
    post("sales/complete", {"receivable_due_date": due}, request("sales"))
    return int(db(f"SELECT sale_id FROM T_sales WHERE invoice_number='{number}'")[0][0])

if mode == "capture":
    check(db("SELECT (SELECT COUNT(*) FROM T_sales),(SELECT COUNT(*) FROM T_customers),"
             "(SELECT COUNT(*) FROM T_customer_collection_receipts)") == [["5", "1", "3"]],
          "POS-13 exact synthetic transaction fixture")
    customer = dict.fromkeys(("email", "phone_number", "address_1", "address_2", "city", "state",
                              "zip", "country", "comments", "tax_id", "account_number", "company_name",
                              "discount", "package_id", "sales_tax_code_id"), "")
    customer.update(first_name="TEST-P13", last_name="Second", date=today + " 10:00:00", employee_id=1)
    second = int(json_ok(post("customers/save", customer, request("customers")),
                         "POS-13 second customer through UI endpoint")["id"])
    invoice(first, "91300", today)
    target = invoice(second, "91301", today)
    invoice(second, "91302", next_date)
    date_path = f"customers/receivableDueDate/{target}"
    for old, new in [(today, next_date), (next_date, today)]:
        post(date_path, {"expected_due_date": old, "due_date": new, "reason": "POS-13 fixture"}, request(date_path))
    path = f"collections/collect/{target}"
    form = request(path)
    key = re.search(r'name="request_key" value="([^"]+)"', form)[1]
    receipt = post(path, {"request_key": key, "amount": "75"}, form)
    retry = post(path, {"request_key": key, "amount": "75"}, receipt)
    check("#4" in receipt and "#4" in retry and paid(target) == 75
          and db("SELECT COUNT(*) FROM T_customer_collection_receipts") == [["4"]],
          "POS-13 replay returns receipt 4 without duplicate cash")
else:
    second = int(db("SELECT customer_id FROM T_sales WHERE invoice_number='91301'")[0][0])

aging = json.loads(request("customers/receivables?format=json"))
rows = {int(row["customer_id"]): row for row in aging["rows"]}
check(set(rows) == {first, second} and aging["outstanding"] == "525.00"
      and aging["overdue"] == "0.00" and rows[first]["today"] == "200.00"
      and rows[second]["today"] == "125.00" and rows[second]["future"] == "200.00",
      "POS-13 aging: 525 outstanding; due today is not overdue")

check(db("SELECT previous_due_date,new_due_date,employee_id FROM T_customer_receivable_due_changes "
         "WHERE reason='POS-13 fixture' ORDER BY previous_due_date")
      == [[today, next_date, "1"], [next_date, today, "1"]],
      "POS-13 audited due-date changes preserved")


def till(day):
    return money(re.findall(r'<div class="summary_row">([^<]+)</div>', report(day, day)["payment_summary"])[-1])

check(till(sold) == 400 and till(today) == 1075,
      "POS-13 till: 400 on sale day; 1,075 on collection day")
check(db("SELECT amount,DATE(received_at) FROM T_customer_collection_receipts ORDER BY receipt_id")
      == [[amount, today] for amount in ("250.00", "350.00", "400.00", "75.00")]
      and paid(3) == 0 and stock() == {"2000000000015": Decimal(13), "2000000000022": Decimal(9)},
      "POS-13 actual-dated receipts, noncash return and inventory agree")

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"), args=[
        "--no-zygote", "--disable-dev-shm-usage", "--disable-breakpad", "--disable-crash-reporter",
        "--disable-background-networking", "--no-proxy-server",
        "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1",
    ])
    context = browser.new_context(service_workers="block")
    context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
    page = context.new_page()
    page.goto(base + "/login")
    page.locator("#input-username").fill(credentials["username"])
    page.locator("input[name=password]").fill(credentials["password"])
    with page.expect_response(lambda r: r.url == base + "/login" and r.request.method == "POST") as login:
        page.locator("button[type=submit],input[type=submit]").first.click()

    check(login.value.status in {302, 303}, "POS-13 Chromium login redirected to authenticated app", login.value.status)

    def statement(customer, day):
        url = f"{base}/customers/statementPrint/{customer}?from={day}&to={day}"
        response = page.goto(url)
        assert response and response.ok and page.url == url, (page.url, response.status if response else None)
        return (money(page.locator("#opening-balance").inner_text()),
                money(page.locator("#closing-balance").inner_text()),
                page.locator("tbody tr[data-kind]").all())

    opening, closing, lines = statement(first, sold)
    check(opening == 0 and closing == 600 and [r.get_attribute("data-kind") for r in lines] == ["invoice"],
          "POS-13 sale-day statement closes at 600 without future receipts")
    for customer, opening, expected, kinds in [
        (first, 600, 200, {"invoice": 2, "collection": 3, "return": 1}),
        (second, 0, 325, {"invoice": 2, "collection": 1}),
    ]:
        old = json.loads(request(f"customers/statement/{customer}?format=json"))
        start, end, lines = statement(customer, today)
        movements = [r.get_attribute("data-kind") for r in lines]
        check(start == opening and end == expected == Decimal(old["outstanding"]) == Decimal(rows[customer]["outstanding"])
              and len(movements) == sum(kinds.values()) and all(movements.count(k) == n for k, n in kinds.items()),
              "POS-13 day statement, legacy balances and aging reconcile per customer")
        running = start
        for line in lines:
            cells = line.locator("td")
            running += money(cells.nth(3).inner_text())
            assert running == money(cells.nth(4).inner_text()), (customer, running)
        check(running == end and page.locator("html").get_attribute("dir") == "rtl"
              and "POS12-CANARY" not in page.content() and "NEW-CONTACT" not in page.content(),
              "POS-13 running amounts reconcile; RTL statement excludes private notes")

    assert page.goto(base + "/customers/collectionQueue?filter=upcoming").ok
    check(page.locator(f'#collection-queue a[href$="/customers/collectionFollowup/{first}"]').count() == 1
          and "NEW-CONTACT" not in page.content(), "POS-13 renewed debt reuses open appointment without exposing notes")
    assert page.goto(base + f"/customers/collectionFollowup/{first}").ok
    check(page.locator(".collection-internal article[data-revision]").count() == 4
          and "POS12-CANARY" in page.locator('article[data-revision="1"]').inner_text(),
          "POS-13 private audit history available and separate from ledger")
    browser.close()

observed = {
    "balances": [rows[first]["outstanding"], rows[second]["outstanding"]],
    "till": [str(till(sold)), str(till(today))],
    "grants": db("SELECT permission_id,person_id,menu_group FROM T_grants "
                 "WHERE permission_id IN ('collection_followup_edit','reports_sales') ORDER BY permission_id,person_id"),
    "events": db("SELECT customer_id,revision,actor_id,event_type,SHA2(snapshot,256) "
                 "FROM T_customer_collection_followup_events ORDER BY customer_id,revision"),
}
if mode == "capture":
    evidence.write_text(json.dumps(observed, sort_keys=True) + "\n")
else:
    check(observed == json.loads(evidence.read_text()), "POS-13 restored totals, grants and audit-event fingerprints match")
