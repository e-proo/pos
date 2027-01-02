#!/usr/bin/env python3
"""Exercise the receiving workspace on seeded, disposable OSPOS only."""
import os
from datetime import datetime
from time import time_ns
from zoneinfo import ZoneInfo
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import sync_playwright

url = os.environ["POS_URL"].rstrip("/")
assert urlparse(url).hostname == "127.0.0.1"
assert os.environ.get("POS_RECEIVING_DISPOSABLE") == "ospos_demo"

pages = {
    "receivings": ("#recv-title", ".recv-register-grid"),
    "quick_receipts": ("#quick-recv-title", "#quick-receipt-draft"),
    "receivings/stockControl": ("#recv-stock-title", "#inventory-as-of-form"),
    "purchase-fx": ("#purchase-fx-title", "#purchase-fx-current"),
    "fx-retail": ("#fx-retail-title", "#fx-add-source"),
    "supplier-payables": ("#supplier-payables-title", "#supplier-invoices"),
    "purchase-supplier-reports": ("#recv-report-title", "[data-report-section=balances]"),
}

section_keys = dict(zip(pages, ("register", "quick", "controls", "rates", "pricing", "payables", "reports")))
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

        def global_destination(path):
            menu = page.locator('.pos-nav-more')
            if not menu.get_attribute('open'):
                # details open is a boolean attribute (empty string).
                if menu.get_attribute('open') is None:
                    menu.locator('summary').click()
            page.locator(f'.pos-app-menu a[href$="/{path}"]').click()
            page.wait_for_url(url + "/" + path)

        go("receivings")
        for path, (title, content) in pages.items():
            if path == "quick_receipts":
                quick_link = page.locator('.recv-section-nav [data-receiving-section="quick"]')
                if not quick_link.is_visible():
                    page.locator('.recv-section-nav .pw-switch').click()
                quick_link.click()
                page.wait_for_url(url + "/" + path)
            elif path != "receivings":
                global_destination(path)
            assert page.locator(title).is_visible(), (path, title)
            assert page.locator(content).first.is_visible(), (path, content)
            assert page.locator('link[href$="/pos-receiving.css"]').count() == 1
            if path == "purchase-supplier-reports":
                assert page.locator('#rw-sidebar').count() == 1
                assert page.locator('.pos-section-header[data-pos-section=reports]').count() == 1
                print(f"PASS shared reports workspace {width}px", flush=True)
                continue
            navigation = page.locator(".recv-section-nav").filter(has=page.locator("[data-receiving-section]"))
            assert navigation.locator('a[aria-current]').get_attribute("data-receiving-section") == section_keys[path]
            actual = set(navigation.locator("a").evaluate_all("els => els.map(e => e.dataset.receivingSection)"))
            expected = ({"register", "quick"} if path in ("receivings", "quick_receipts")
                        else {"items", "negative", "rates", "pricing", "controls"} if path in ("receivings/stockControl", "purchase-fx", "fx-retail")
                        else {"supplier_directory", "payables"} if path == "supplier-payables"
                        else {"report_directory", "reports"})
            assert actual == expected, (path,actual)
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
            print(f"PASS RTL workspace and reorganized navigation {width}px: {path}", flush=True)

        global_destination("fx-retail")
        dialog = page.locator("#fx-cost-source")
        assert dialog.is_hidden() and not page.locator("#fx-settings-form").count()
        tab = page.locator(".recv-fx-nav a[aria-current]")
        assert tab.get_attribute("data-fx-tab") == "proposals"
        for section, marker in (("attention", "#fx-attention"), ("sources", "#fx-candidates"), ("history", "section.pos-stock-module")):
            page.locator(f".recv-fx-nav [data-fx-tab={section}]").click()
            page.wait_for_url(url + "/fx-retail?tab=" + section)
            assert tab.get_attribute("data-fx-tab") == section and page.locator(marker).is_visible()
            assert page.locator("section.pos-stock-module:visible").count() == 1
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")

        go("office")
        page.locator('a[href$="/office/pricing-settings"]').click()
        page.wait_for_url(url + "/office/pricing-settings")
        settings = page.locator("#fx-settings-form")
        settings.locator("#fx-step").wait_for()
        assert settings.locator("#fx-step").bounding_box()["height"] >= 44
        if width == 1440:
            step = settings.locator("#fx-step")
            original = step.input_value()
            chosen = "10" if original == "100" else "100"
            assert set(step.locator("option").evaluate_all("els => els.map(e => e.value)")) == {"10", "100"}
            step.select_option(chosen)
            with page.expect_response(lambda r: r.url == url + "/office/pricing-settings" and r.request.method == "POST") as saved:
                settings.locator('button[type="submit"]').click()
            assert saved.value.status == 303
            page.locator(".alert-success").wait_for()
            assert step.input_value() == chosen
            step.select_option(original)
            settings.locator('button[type="submit"]').click()
            page.locator(".alert-success").wait_for()
            assert step.input_value() == original

        go("fx-retail?tab=sources")
        page.locator("#fx-add-source").click()
        assert dialog.evaluate("e => e.matches(':modal')")
        assert page.locator("#fx-q").evaluate("e => e === document.activeElement")
        page.keyboard.press("Escape")
        assert dialog.is_hidden()
        assert page.locator("#fx-add-source").evaluate("e => e === document.activeElement")
        page.locator("#fx-add-source").click()
        search_form = page.locator(".recv-fx-search")
        search_box = search_form.locator("#fx-q").bounding_box()
        assert search_box["width"] >= (150 if width <= 390 else 350)
        source = page.locator("#fx-source-form")
        cost, reference = (source.locator(selector).bounding_box() for selector in ("#fx-cost", "#fx-ref"))
        if width <= 390:
            assert reference["y"] > cost["y"] and abs(reference["width"] - cost["width"]) <= 2
        else:
            assert abs(reference["y"] - cost["y"]) <= 3
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        if width in (390, 1440):
            search_form.locator("#fx-q").fill("2000000000015")
            search_form.locator('button[type="submit"]').click()
            page.locator("#fx-source-results").wait_for()
            assert page.locator("#fx-q").input_value() == "2000000000015"
            assert page.locator("#fx-source-results tbody tr").count() == 1
            assert "حليب مستورد" in page.locator("#fx-source-results").inner_text()
            assert source.locator("#fx-item").input_value()
            assert source.locator("#fx-invoice-line option").count() > 1
            assert source.locator("#fx-invoice-line").get_attribute("aria-describedby") == "fx-invoice-help"
            expected_keys = {"item_id", "invoice_line_id", "currency", "cost", "reference", "kind", "margin"}
            assert expected_keys <= set(source.evaluate("form => Array.from(new FormData(form).keys())"))
            assert dialog.evaluate("e => e.matches(':modal')")
            assert tab.get_attribute("data-fx-tab") == "sources"
            if width == 1440:
                source.locator("#fx-ref").fill("QA invalid cost reference")
                source.locator("#fx-cost").fill("invalid")
                source.locator("#fx-kind").select_option("fixed")
                source.locator("#fx-margin").fill("50")
                with page.expect_response(lambda r: r.url.endswith("/fx-retail/source") and r.request.method == "POST") as rejected:
                    source.locator('button[type="submit"]').click()
                assert rejected.value.status == 422, rejected.value.status
                dialog.locator('[role="alert"]').wait_for()
                assert dialog.evaluate("e => e.matches(':modal')")
                assert source.locator("#fx-ref").input_value() == "QA invalid cost reference"
        dialog.locator('form[method=dialog] button').click()
        assert dialog.is_hidden()
        print(f"PASS {width}px: separate repricing pages, Office settings and cost source dialog", flush=True)
        choice = page.locator("#fx-candidate-table tbody tr").filter(has_text="حليب مستورد").first
        assert choice.locator("strong").is_visible()
        assert choice.locator("td").count() == 5
        preview_form = page.locator("#fx-preview-form")
        preview_button = preview_form.locator('button[type="submit"]')
        assert preview_button.is_disabled()
        choice.locator("input").check()
        assert not preview_button.is_disabled()
        assert preview_form.locator("output").inner_text() == "1"
        preview_button.click()
        card = page.locator("#fx-review-table tbody tr")
        card.wait_for()
        assert card.count() == 1 and card.locator("td").count() == 8
        if card.locator("select").count():
            assert card.locator("select").input_value() == "skip"
        card.locator("details summary").click()
        assert card.locator("details").get_attribute("open") is not None
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        print(f"PASS pricing selection and preview {width}px", flush=True)

        global_destination("receivings")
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
        line.locator(".is-delete button").click()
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
        invoice_links = page.locator("#supplier-invoices tbody a").evaluate_all("els => els.map(e => e.href)")
        have_voucher = False
        for invoice in invoice_links:
            go(urlparse(invoice).path.lstrip("/"))
            assert page.locator("#supplier-invoice-title").is_visible()
            assert '/supplier-payables?supplier=' in page.locator('#supplier-profile-destinations a[aria-current]').get_attribute('href')
            voucher = page.locator('section[aria-labelledby=supplier-history] a[href*="/voucher/"]').first
            if voucher.count() > 0:
                go(urlparse(voucher.get_attribute("href")).path.lstrip("/"))
                assert page.locator(".recv-workspace h1").is_visible()
                assert page.locator('#supplier-profile-destinations a[aria-current]').count() == 1
                have_voucher = True
                break
        assert have_voucher

        go("purchase-supplier-reports")
        tabs = page.locator(".recv-report-tabs")
        assert tabs.locator("a").count() == 5
        page.locator('[data-report-section="balances"] .report-table').wait_for()
        assert page.locator('[data-report-section="balances"] .report-label').first.is_visible() == (width < 768)
        form = page.locator(".report-filters")
        form.locator("[name=currency]").select_option("SAR")
        period = {key: form.locator(f"[name={key}]").input_value() for key in ("from", "through")}
        form.locator('button[type="submit"]').click()
        for key in ("activity", "aging_totals", "aging", "drawer", "balances"):
            tabs.locator(f"[data-report-tab={key}]").click()
            assert parse_qs(urlparse(page.url).query) == {"tab": [key], "currency": ["SAR"], **{k: [v] for k, v in period.items()}}
            assert tabs.locator('a[aria-current="page"]').get_attribute("data-report-tab") == key
            assert page.locator("[data-report-section]").count() == 1
            assert page.locator(f"[data-report-section={key}]").is_visible()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
        tabs.locator("[data-report-tab=activity]").click()
        form.locator("[name=currency]").select_option("USD")
        form.locator('button[type="submit"]').click()
        assert tabs.locator('a[aria-current="page"]').get_attribute("data-report-tab") == "activity"
        assert page.locator("[data-report-section=activity]").is_visible()
        print_path = page.locator('.report-actions a[href*="/print"]').get_attribute("href")
        assert "tab=" not in print_path and "currency=USD" in print_path
        export_path = page.locator('.report-actions a[href*="/export"]').get_attribute("href")
        assert "tab=" not in export_path and "currency=USD" in export_path
        export = page.request.get(export_path)
        assert export.ok and export.body().startswith(b"\xef\xbb\xbf")
        assert b"balances," in export.body() and b"activity," in export.body()
        go(urlparse(print_path).path.lstrip("/") + "?" + urlparse(print_path).query)
        assert page.locator(".recv-section-nav").count() == 0
        assert page.locator("[data-report-section]").count() == 5
        page.emulate_media(media="print")
        assert page.locator(".report-table").first.is_visible()
        assert page.locator("button.print_hide").is_hidden()
        assert not errors, (width, errors)
        print(f"PASS {width}px: register item, invoice, voucher, and print", flush=True)
        page.close()
    browser.close()
