#!/usr/bin/env python3
"""Read-only responsive browser checks against the isolated pos-phase2.py fixture."""
import os
import re
from pathlib import Path
from runpy import run_path
from playwright.sync_api import expect, sync_playwright

fixture = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db, check = (fixture[key] for key in ("base", "schema", "db", "check"))
assert fixture["urlsplit"](base).hostname in {"127.0.0.1", "localhost"}
assert re.fullmatch(r"(?:pos|ospos)[a-z0-9_]*(?:acceptance|test)[a-z0-9_]*", schema)
assert db("SELECT DATABASE()") == [[schema]]
customer, open_sale = db("SELECT customer_id, sale_id FROM T_customer_receivables WHERE sale_id=2")[0]
assert customer.isdigit() and open_sale.isdigit()
tables = "T_sales, T_sales_payments, T_customer_receivables, T_customer_collection_receipts, T_customer_collection_followup_events"
before = db("CHECKSUM TABLE " + tables)

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
                               args=["--no-proxy-server", "--disable-background-networking", "--disable-dev-shm-usage"])
    for width in (320, 390, 1280):
        with browser.new_context(viewport={"width": width, "height": 880}, has_touch=width < 768,
                                 is_mobile=width < 768, service_workers="block") as context:
            context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base.rstrip("/") + "/") else route.abort())
            page = context.new_page()
            page.goto(base.rstrip("/") + "/login")
            page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
            page.locator("input[name=password]").fill(os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
            page.locator("button[type=submit],input[type=submit]").first.click()
            for path, target in (
                ("customers/receivables", "#receivables-table"),
                (f"customers/statement/{customer}", ".pos-credit-table"),
                (f"customers/collectionFollowup/{customer}", "#collection-record"),
                ("customers/collectionQueue", "#collection-filter"),
                (f"customers/receivableDueDate/{open_sale}", "input[name=expected_due_date]"),
                (f"collections/collect/{open_sale}", "#collection-amount"),
                ("collections/receipt/1", ".pos-credit-receipt"),
                (f"customers/statementPrint/{customer}", "main"),
            ):
                response = page.goto(base.rstrip("/") + "/" + path)
                check(response.ok and page.locator(target).count() == 1, f"{width}px opens {path}")
                expect(page.locator("html")).to_have_attribute("dir", "rtl")
                check(page.evaluate("document.documentElement.scrollWidth <= innerWidth"), f"{width}px no page overflow on {path}")
                if path in ("customers/receivables", f"customers/statement/{customer}"):
                    row = page.locator(".pos-credit-table tbody tr").first
                    check(row.evaluate("(el) => getComputedStyle(el).display") == ("grid" if width < 768 else "table-row"),
                          f"{width}px switches cards/table on {path}")
                    if width < 768:
                        expect(row.locator(".pos-credit-mobile-label").first).to_be_visible()
                if path.startswith("collections/collect/"):
                    assert page.locator(target).get_attribute("inputmode") == "decimal"
                    check(page.locator(target).bounding_box()["height"] >= 44, f"{width}px amount touch target")
                if path.startswith("customers/statementPrint/"):
                    page.emulate_media(media="print")
                    expect(page.locator(".controls")).to_be_hidden()
                    page.emulate_media(media="screen")
    browser.close()
check(before == db("CHECKSUM TABLE " + tables), "POS-28 read-only browser test made no sales or ledger writes")
