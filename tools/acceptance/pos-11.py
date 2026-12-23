#!/usr/bin/env python3
"""Arabic period statement and A4 acceptance after pos-phase2.py, in a disposable DB."""
import os
import re
import subprocess
from datetime import date, timedelta
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from tempfile import TemporaryDirectory
from urllib.parse import urlencode

from playwright.sync_api import expect, sync_playwright

fixture = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db, check = (fixture[key] for key in ("base", "schema", "db", "check"))
check(fixture["urlsplit"](base).hostname in {"127.0.0.1", "localhost"}, "POS-11 loopback only")
check(re.fullmatch(r"(?:pos|ospos)[a-z0-9_]*(?:acceptance|test)[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-11 exact disposable schema")
check(db("SELECT COUNT(*) FROM T_sales") == [["5"]]
      and db("SELECT COUNT(*) FROM T_customers") == [["1"]], "POS-11 expected phase 2 fixture only")

customer, invoice_at = db("SELECT customer_id, opened_at FROM T_customer_receivables WHERE sale_id=1")[0]
received_at = db("SELECT received_at FROM T_customer_collection_receipts WHERE receipt_id=1")[0][0]
yesterday, today = invoice_at[:10], received_at[:10]
empty_day = (date.fromisoformat(yesterday) - timedelta(days=1)).isoformat()
tomorrow = (date.fromisoformat(today) + timedelta(days=1)).isoformat()
check(yesterday < today, "POS-11 invoice and collections have distinct shop-local days")
check(customer.isdigit(), "POS-11 fixture customer identifier")

# The returned amount uses the refund sale's timestamp. Test the end-of-day boundary explicitly.
db(f"UPDATE T_sales SET sale_time='{today} 23:59:59' WHERE sale_id=3; "
   f"UPDATE T_people SET comments='PRIVATE-POS11-CANARY' WHERE person_id={customer}; "
   "UPDATE T_sales SET comment='PRIVATE-POS11-CANARY' WHERE sale_id=1;")
tables = ("sales", "sales_payments", "item_quantities", "customer_receivables",
          "customer_collection_receipts", "customer_return_credits")
snapshot = lambda: db("CHECKSUM TABLE " + ", ".join("T_" + name for name in tables))


def open_session(browser, profile):
    context = browser.new_context(**profile, service_workers="block")
    context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
    page = context.new_page()
    page.goto(base + "/login")
    page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
    page.locator("input[name=password]").fill(os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
    with page.expect_response(lambda r: r.url == base + "/login" and r.request.method == "POST"):
        page.locator("button[type=submit],input[type=submit]").first.click()
    return context, page


def value(locator):
    display = locator.inner_text().translate(str.maketrans({"٫": ".", "٬": ",", "−": "-"}))
    digits = re.search(r"\d[\d,]*(?:\.\d+)?", display)
    assert digits, display
    return Decimal(digits.group().replace(",", "")) * (-1 if "-" in display else 1)


def open_period(page, start, end):
    page.locator("input[name=from]").fill(start)
    page.locator("input[name=to]").fill(end)
    with page.expect_navigation() as nav:
        page.get_by_role("button", name="عرض الكشف").click()
    assert nav.value.ok


before = snapshot()
path = f"/customers/statementPrint/{customer}"
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"), args=[
        "--no-zygote", "--disable-dev-shm-usage", "--disable-breakpad", "--disable-crash-reporter",
        "--disable-background-networking", "--no-proxy-server",
        "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1",
    ])
    anon = browser.new_context()
    unauthenticated = anon.request.get(base + path, max_redirects=0)
    check(unauthenticated.status in (302, 303, 401, 403) and "Test-P1 Customer" not in unauthenticated.text(),
          "POS-11 anonymous visitor receives no statement")
    anon.close()
    for profile in ({"viewport": {"width": 1366, "height": 900}}, p.devices["Pixel 7"]):
        context, page = open_session(browser, profile)
        page.goto(base + "/customers")
        page.locator("#title_bar").get_by_role("link", name="المدينون والمتأخرات").click()
        page.locator("#receivables-table tbody a").click()
        page.get_by_role("link", name="كشف حسب الفترة / طباعة").click()
        expect(page.locator("html")).to_have_attribute("dir", "rtl")
        expect(page.locator("html")).to_have_attribute("lang", "ar-EG")
        check(page.locator("body").evaluate("(b) => b.scrollWidth <= innerWidth"),
              f"POS-11 customers → aging → statement, Arabic RTL, no page overflow {page.viewport_size}")

        open_period(page, yesterday, yesterday)
        check(value(page.locator("#opening-balance")) == 0 and value(page.locator("#closing-balance")) == 600
              and page.locator("main tbody tr[data-kind]").count() == 1
              and page.locator("main tbody tr[data-kind] time").inner_text() == invoice_at,
              "POS-11 yesterday closes at 600; no later collections or returns")

        open_period(page, today, today)
        rows = page.locator("main tbody tr[data-kind]")
        kinds = [row.get_attribute("data-kind") for row in rows.all()]
        check(value(page.locator("#opening-balance")) == 600 and value(page.locator("#closing-balance")) == 400
              and kinds.count("collection") == 2 and kinds.count("invoice") == 1 and kinds.count("return") == 1,
              "POS-11 today: opening 600 + invoice 600 - receipts 600 - return 200 = 400")
        check(rows.filter(has_text="سند قبض").first.get_by_text("81201", exact=True).count() == 1
              and page.locator('tr[data-kind="collection"] time').first.inner_text() == received_at
              and page.locator('tr[data-kind="return"] time').inner_text() == today + " 23:59:59"
              and page.locator('tr[data-kind="return"] .reference').inner_text().split()[-1] == "81202",
              "POS-11 shows collection time, end-of-day return, and original invoice references")
        balance = Decimal(600)
        for row in rows.all():
            balance += value(row.locator("td").nth(3))
            assert value(row.locator("td").nth(4)) == balance, (row.inner_text(), balance)
        aging = context.request.get(base + "/customers/receivables?format=json").json()
        legacy = context.request.get(base + f"/customers/statement/{customer}?format=json").json()
        check(balance == Decimal(aging["rows"][0]["outstanding"]) == Decimal(legacy["outstanding"]),
              "POS-11 every running balance reconciles; current cutoff matches aging and legacy")
        check("PRIVATE-POS11-CANARY" not in page.content(), "POS-11 private notes omitted")

        open_period(page, empty_day, empty_day)
        check(page.get_by_text("لا توجد حركات", exact=False).is_visible()
              and value(page.locator("#opening-balance")) == value(page.locator("#closing-balance")) == 0,
              "POS-11 empty period displays zero without a fake movement")

        for invalid in ({"from": "2026-02-30"}, {"from[]": today}, {"from": today, "to": yesterday}, {"to": tomorrow}):
            response = context.request.get(base + path + "?" + urlencode(invalid))
            assert response.status == 400 and "إلى تاريخ" in response.text() and "id=\"print-statement\"" not in response.text()
        check(True, "POS-11 invalid, array, reversed, and future periods reject without printable data")
        response = context.request.get(base + "/customers/statementPrint/999999")
        check(response.status == 404, "POS-11 missing customer returns 404")
        response = context.request.get(base + path)
        check("no-store" in response.headers["cache-control"], "POS-11 statements are not cacheable")
        context.close()
    check(before == snapshot(), "POS-11 viewing statements has zero ledger, till, sale or inventory writes")

    context, page = open_session(browser, {"viewport": {"width": 1280, "height": 900}})
    db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
    try:
        response = context.request.get(base + path)
        check(response.status == 403 and "Test-P1 Customer" not in response.text(),
              "POS-11 employee without sales reports grant cannot read/print")
    finally:
        db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES ('reports_sales',1,'office')")

    # Synthetic stress rows only: same-second ties ordered by sale ID, cents remain visible in YER.
    values = ", ".join(
        f"('{today} 23:58:00', {customer}, 1, '', 'TEST-POS11-{n:03d}')"
        for n in range(1, 96)
    )
    db(f"INSERT INTO T_sales (sale_time, customer_id, employee_id, comment, invoice_number) VALUES {values}; "
       "INSERT INTO T_customer_receivables (sale_id, customer_id, employee_id, original_due, opened_at) "
       "SELECT sale_id, customer_id, employee_id, 0.17, sale_time FROM T_sales "
       "WHERE invoice_number LIKE 'TEST-POS11-%'")
    before_print = snapshot()
    page.goto(base + path + "?" + urlencode({"from": today, "to": today}))
    expect(page.locator("main tbody tr[data-kind]")).to_have_count(99)
    check(value(page.locator("#closing-balance")) == Decimal("416.15")
          and value(page.get_by_text("TEST-POS11-001", exact=True).locator("../..").locator("td").nth(3)) == Decimal("0.17"),
          "POS-11 fractional amounts remain visible and exact with store zero-decimal settings")
    page.evaluate("window.print = () => { window.didPrint = true; }")
    page.get_by_role("button", name="طباعة / حفظ PDF").click()
    check(page.evaluate("window.didPrint"), "POS-11 print button invokes browser printing")
    page.emulate_media(media="print")
    expect(page.locator(".controls")).to_be_hidden()
    check(page.locator("main thead").evaluate("(head) => getComputedStyle(head).display") == "table-header-group",
          "POS-11 print CSS repeats headers and hides all controls")
    with TemporaryDirectory() as output:
        file = str(Path(output) / "statement.pdf")
        page.pdf(path=file, prefer_css_page_size=True)
        pdf = subprocess.check_output(["pdfinfo", file], text=True)
        pages = int(re.search(r"^Pages:\s+(\d+)", pdf, re.M)[1])
        check(pages > 1 and "A4" in pdf, f"POS-11 actual Chromium PDF: {pages} A4 pages")
        rendered = subprocess.check_output(["pdftotext", "-layout", file, "-"], text=True)
        printed = re.findall(r"TEST-POS11-\d{3}", rendered)
        check(printed == [f"TEST-POS11-{n:03d}" for n in range(1, 96)]
              and "PRIVATE-POS11-CANARY" not in rendered,
              "POS-11 PDF contains all 95 same-second references in order, without private notes")
    check(before_print == snapshot(), "POS-11 PDF preview/print leaves all financial tables untouched")
    context.close()
    browser.close()
