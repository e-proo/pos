#!/usr/bin/env python3
"""Read-only financial previews on a synthetic POS-40 workspace after the scale check."""
import os
import re
from pathlib import Path
from runpy import run_path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

fx = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, db = fx["base"], fx["db"]
if not __debug__ or urlsplit(base).hostname not in ("127.0.0.1", "localhost"):
    raise SystemExit("Loopback test server with assertions required")
assert re.fullmatch(r"pos40_workspace_[0-9]+_test", fx["schema"])
assert db("SELECT DATABASE()") == [[fx["schema"]]]
assert db("SELECT COUNT(*) FROM T_people WHERE first_name LIKE 'QAW40Scale%'") == [["2000"]]
cid, sale = db("SELECT person_id,sale_id FROM T_people JOIN T_customer_receivables ON person_id=customer_id "
               "WHERE UPPER(first_name)='TEST-P1' ORDER BY sale_id DESC LIMIT 1")[0]
receipt = db("SELECT MIN(receipt_id) FROM T_customer_collection_receipts")[0][0]
ledger = "CHECKSUM TABLE T_customer_receivables,T_customer_collection_receipts,T_customer_opening_balances,T_sales,T_inventory"
before = db(ledger)
errors = []
with sync_playwright() as app:
    browser = app.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
                                  args=["--no-zygote", "--disable-dev-shm-usage"])
    ctx = browser.new_context(has_touch=True, is_mobile=True, service_workers="block")
    ctx.route("**/*", lambda r: r.continue_() if r.request.url.startswith((base + "/", "blob:", "data:")) else r.abort())
    page = ctx.new_page()
    page.set_default_timeout(30000)
    page.on("pageerror", lambda e: errors.append(str(e)))
    page.goto(base + "/login")
    page.fill("#input-username", os.environ.get("POS_TEST_USERNAME", "admin"))
    page.fill("[name=password]", os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
    page.click("#submit-button")
    page.wait_for_url(lambda url: not url.endswith("/login"))

    def visit(path):
        assert page.goto(base + "/" + path).ok, path
        page.evaluate("document.fonts.ready")
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1"), (width, path)
        print("PASS", width, path, flush=True)

    for width in (390, 1280, 320, 768, 992):
        page.close()
        page = ctx.new_page()
        page.set_default_timeout(30000)
        page.on("pageerror", lambda e: errors.append(str(e)))
        page.set_viewport_size({"width": width, "height": 844})
        visit("customers")
        expect(page.locator(".people-row-trigger").last).to_be_visible()
        if width < 768:
            page.locator(".card-views").first.scroll_into_view_if_needed()
            top = page.evaluate("scrollY")
            session = ctx.new_cdp_session(page)
            for _ in range(3):
                for offset in range(0, 421, 35):
                    session.send("Input.dispatchTouchEvent", {
                        "type": "touchMove" if offset else "touchStart",
                        "touchPoints": [{"x": width // 2, "y": 640 - offset}]})
                    page.wait_for_timeout(24)
                session.send("Input.dispatchTouchEvent", {"type": "touchEnd", "touchPoints": []})
                page.wait_for_timeout(150)
            session.detach()
            assert page.evaluate("scrollY") > top + 600, "Swipe trapped in directory"
        search = page.locator(".fixed-table-toolbar .search input")
        with page.expect_response(lambda r: "/customers/search?" in r.url and "Test-P1" in r.url):
            search.fill("Test-P1")
            search.press("Tab")
        trigger = page.locator(f'[popovertarget="customer-row-actions-{cid}"]')
        expect(trigger).to_be_visible()
        trigger.click()
        page.locator('.people-row-menu:popover-open a[href*="/profile/"]').click()
        page.wait_for_url(f"**/customers/profile/{cid}")
        page.locator(".people-profile .pos-section-actions [data-customer-origin]").click()
        expect(search).to_have_value("Test-P1")
        expect(trigger).to_be_visible()
        visit("customers/receivables?filter=all&sort=name&q=Test-P1")
        page.locator(f'tr[data-customer-id="{cid}"] th a[href$="/customers/statement/{cid}"]').click()
        back = page.locator("#customer-destinations [data-customer-origin]")
        expect(back).to_have_attribute("href", re.compile("sort=name"))
        assert parse_qs(urlsplit(back.get_attribute("href")).query)["q"] == ["Test-P1"]
        visit(f"customers/statement/{cid}?collect=1")
        visit(f"collections/collect/{sale}")
        page.click("#collection-full")
        expect(page.locator("#collection-projected-amount")).to_have_text("0.00")
        page.fill("#collection-amount", "25.25")
        expect(page.locator("#collection-projected-amount")).to_have_text("374.75")
        visit(f"collections/receipt/{receipt}")
        receipt_pdf = page.locator('[data-receipt-download]')
        expect(receipt_pdf).to_have_attribute('href', re.compile(r'^blob:'))
        with page.expect_download() as download:
            receipt_pdf.click()
        assert download.value.path().read_bytes().startswith(b'%PDF-')
        visit(f"customers/receivableDueDate/{sale}")
        visit(f"customers/statementPrint/{cid}?range=all")
        page.locator('.controls a[href*="from="]').first.click()
        page.wait_for_load_state("load")
        with page.expect_download() as download:
            page.click('.statement-export-excel')
        assert download.value.path().read_bytes().startswith(b"PK")
        assert not errors, errors
        page.locator('#print-statement').click()
        expect(page.locator('#statement-pdf-dialog')).to_be_visible()
        page.locator('#statement-pdf-dialog [name=scope][value=ledger]').check()
        page.locator('#statement-pdf-generate').click()
        statement_pdf=page.locator('#statement-pdf-download')
        expect(statement_pdf).to_be_visible()
        with page.expect_download() as download:
            statement_pdf.click()
        assert download.value.path().read_bytes().startswith(b'%PDF-')
        page.locator('#statement-pdf-close').click()
        for kind in ("sales", "collections", "returns", "aging"):
            visit(f"customers/activity/{cid}?kind={kind}")
            assert urlsplit(page.url).path == f"/customers/statementPrint/{cid}"
            assert parse_qs(urlsplit(page.url).query)["tab"] == [kind if kind in ("collections","aging") else "purchases"]
            if kind == "sales":
                page.locator(".activity-period a[href*='from=']").first.click()
                page.select_option("select[name=type]", "mixed")
                page.click(".people-activity-filter button")
                assert "type=mixed" in page.url and "from=" in page.url
        visit("customers/collectionQueue")
        visit(f"customers/collectionFollowup/{cid}")
        page.locator("#collection-record [data-next-date]").first.click()
        assert page.input_value("#record-next_on")
        visit("opening-balances")
        opening_search=page.locator("#opening-customer-search")
        expect(opening_search).to_have_class(re.compile(r"ui-autocomplete-input"))
        with page.expect_response(lambda r: "customers/suggest" in r.url) as response:
            opening_search.fill("Test-P1")
        assert response.value.ok
        page.locator(".ui-autocomplete:visible .ui-menu-item").first.click()
        expect(page.locator("#opening-customer_id")).to_have_value(cid)
        page.locator(".opening-extra summary").click()
        page.fill("#opening-source_ref", "POS44-PREVIEW")
        page.fill("#opening-amount", "500")
        page.click(".pos-credit-entry button[type=submit]")
        expect(page.locator("[name=confirmed]")).not_to_be_checked()
        assert "POS44-PREVIEW" in page.inner_text("body")
        assert not errors, errors
    browser.close()
assert db(ledger) == before
print("PASS preview, download and navigation leave financial and inventory records unchanged")
