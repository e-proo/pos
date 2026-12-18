#!/usr/bin/env python3
"""Exercise the receiving workspace on seeded, disposable OSPOS only."""
import os
from datetime import datetime
from time import time_ns
from zoneinfo import ZoneInfo
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright

url = os.environ["POS_URL"].rstrip("/")
assert urlparse(url).hostname == "127.0.0.1"
assert os.environ.get("POS_RECEIVING_DISPOSABLE") == "ospos_demo"

pages = {
    "receivings": ("#recv-title", ".recv-register-grid"),
    "quick_receipts": ("#quick-recv-title", "#quick-receipt-draft"),
    "receivings/stockControl": ("#recv-stock-title", "#inventory-as-of-form"),
    "purchase-fx": ("#purchase-fx-title", ".recv-rate"),
    "fx-retail": ("#fx-retail-title", "#fx-source-form"),
    "supplier-payables": ("#supplier-payables-title", ".recv-invoice"),
    "purchase-supplier-reports": ("#recv-report-title", "[data-report-section=balances]"),
}

with sync_playwright() as pw:
    browser = pw.chromium.launch(
        executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
        args=["--no-zygote", "--disable-dev-shm-usage", "--no-proxy-server"],
    )
    for width in (320, 390, 768, 1440):
        page = browser.new_page(viewport={"width": width, "height": 950}, has_touch=width < 768, is_mobile=width < 768)
        page.set_default_timeout(8000)
        page.set_default_navigation_timeout(12000)
        page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(url + "/") else route.abort())
        errors = []
        page.on("pageerror", lambda exc: errors.append(str(exc)))

        def go(path):
            response = page.goto(url + "/" + path)
            assert response and response.ok, (width, path, response.status if response else None)
            assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 2"), (width, path)
            assert page.locator("html").get_attribute("dir") == "rtl"

        page.goto(url + "/login")
        page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        with page.expect_response(lambda r: r.url == url + "/login" and r.request.method == "POST"):
            page.locator("#submit-button").click()
        page.wait_for_url(lambda target: not target.endswith("/login"))

        for path, (title, content) in pages.items():
            go(path)
            assert page.locator(title).is_visible(), (path, title)
            assert page.locator(content).first.is_visible(), (path, content)
            assert page.locator('link[href$="/pos-receiving.css"]').count() == 1
            print(f"PASS RTL workspace {width}px: {path}", flush=True)

        go("receivings")
        page.locator(".recv-tools summary").click()
        assert page.locator(".recv-tools a").count() == 6
        assert {urlparse(link).path.lstrip("/") for link in page.locator(".recv-tools a").evaluate_all("els => els.map(e => e.href)")} == set(pages) - {"receivings"}
        item = page.locator("#item")
        item.wait_for()
        page.wait_for_function("document.querySelector('#item').classList.contains('ui-autocomplete-input')")
        assert item.input_value() == ""
        item.fill("2000000000015")
        item.press("Enter")
        line = page.locator("#cart_contents .pos-stock-register-line").first
        line.wait_for()
        assert line.locator('input[name="quantity"]').is_visible()
        assert page.locator("#finish_receiving_button").evaluate("e => e.tagName") == "BUTTON"
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 2")
        line.locator(".is-delete a").click()
        page.locator(".recv-empty").first.wait_for()

        go("quick_receipts")
        fields = page.locator("#quick-receipt-draft")
        assert fields.locator('input[name="item_id"]').is_visible()
        assert fields.locator('input[name="supplier_id"]').is_visible()
        assert fields.locator('button[type="submit"]').bounding_box()["height"] >= 44
        if width == 390:
            for field, search, expected in (
                ("#quick-supplier-search", "المورد المحلي", "المورد المحلي التجريبي"),
                ("#quick-item-search", "2000000000015", "حليب مستورد"),
            ):
                page.wait_for_function("(s) => document.querySelector(s).classList.contains('ui-autocomplete-input')", arg=field)
                page.locator(field).fill(search)
                page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text=expected).first.click()
            item_id = fields.locator('[name="item_id"]').input_value()
            assert item_id and fields.locator('[name="supplier_id"]').input_value()
            draft_ref = f"DEMO-UI-{time_ns()}"
            fields.locator('[name="receiving_reference"]').fill(draft_ref)
            fields.locator('[name="units_received"]').fill("1")
            fields.locator('button[type="submit"]').click()
            page.locator("#quick-receipt [data-state=draft]").wait_for()
            assert draft_ref in page.locator("main").inner_text()
            go("receivings/stockControl")
            as_of = page.locator("#inventory-as-of-form")
            as_of.locator('[name="item_id"]').fill(item_id)
            as_of.locator('[name="as_of"]').fill(datetime.now(ZoneInfo("Asia/Aden")).date().isoformat())
            as_of.locator('button[type="submit"]').click()
            page.locator("#inventory-as-of-result").wait_for()
            assert page.locator("#inventory-current-balance").inner_text().strip()
            print("PASS 390px: quick draft and read-only stock balance", flush=True)

        go("supplier-payables")
        invoice_links = page.locator(".recv-invoice a").evaluate_all("els => els.map(e => e.href)")
        have_voucher = False
        for invoice in invoice_links:
            go(urlparse(invoice).path.lstrip("/"))
            assert page.locator("#supplier-invoice-title").is_visible()
            voucher = page.locator('section[aria-labelledby=supplier-history] a[href*="/voucher/"]').first
            if voucher.count() > 0:
                go(urlparse(voucher.get_attribute("href")).path.lstrip("/"))
                assert page.locator(".recv-workspace h1").is_visible()
                have_voucher = True
                break
        assert have_voucher

        go("purchase-supplier-reports")
        assert page.locator(".recv-report-links a").count() >= 4
        page.locator('[data-report-section="balances"] .report-table').wait_for()
        assert page.locator('[data-report-section="balances"] .report-label').first.is_visible() == (width < 768)
        print_path = page.locator('.report-actions a[href*="/print"]').get_attribute("href")
        go(urlparse(print_path).path.lstrip("/") + "?" + urlparse(print_path).query)
        page.emulate_media(media="print")
        assert page.locator(".report-table").first.is_visible()
        assert page.locator("button.print_hide").is_hidden()
        assert not errors, (width, errors)
        print(f"PASS {width}px: register item, invoice, voucher, and print", flush=True)
        page.close()
    browser.close()
