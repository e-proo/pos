#!/usr/bin/env python3
"""Exercise shared tables and unchanged record controls against an isolated demo."""
import os
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright, expect

url = os.environ["POS_URL"].rstrip("/")
assert urlparse(url).hostname == "127.0.0.1"
assert os.environ.get("POS_RECEIVING_DISPOSABLE") == "ospos_demo"

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
                                 args=["--no-zygote", "--disable-dev-shm-usage", "--no-proxy-server"])
    for width in (390, 1440):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.set_default_timeout(7000)
        page.route("**/*", lambda route: route.continue_() if route.request.url.startswith(url + "/") else route.abort())
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))

        def go(path):
            response = page.goto(f"{url}/{path}")
            assert response and response.ok, (path, response.status if response else None)
            assert page.locator("html").get_attribute("dir") == "rtl"
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2"), path

        go("login")
        page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda target: not target.endswith("/login"))
        for path in ("items", "customers"):
            go(path)
            expect(page.locator(".bootstrap-table #table tbody tr").first).to_be_visible()
            expect(page.locator(".bootstrap-table .search input")).to_be_visible()
        go("customers/receivables")
        expect(page.locator("#receivables-table tbody tr").first).to_be_visible()
        expect(page.locator(".pos-table-shell .pos-table-columns")).to_be_visible()
        assert page.locator(".pos-table-toolbar input[type=search]").count() == 0
        assert page.locator('form input[name="q"]').count() == 1
        statement = page.locator("#receivables-table a[href*='/statement/']").first.get_attribute("href")
        go(urlparse(statement).path.lstrip("/"))
        expect(page.locator("table[data-pos-grid] tbody tr").first).to_be_visible()
        go("customers/collectionQueue?filter=open")
        expect(page.locator("#collection-queue tbody tr").first).to_be_visible()

        go("purchase-fx")
        history = page.locator(".pos-table-shell").filter(has=page.locator("#purchase-fx-history"))
        search = history.locator("input[type=search]")
        search.fill("DEMO-SAR-٤١٣")
        expect(history.locator("tbody tr:visible")).to_have_count(1)
        assert "DEMO-SAR-413" in history.locator("tbody tr:visible").inner_text()
        search.fill("missing-rate-for-qa")
        expect(history.locator("tbody tr:visible")).to_have_count(0)
        expect(history.locator(".pos-table-empty")).to_be_visible()
        search.clear()
        sort = history.locator("th").nth(2).locator("button")
        sort.click()
        expect(history.locator("th").nth(2)).to_have_attribute("aria-sort", "ascending")
        rates = history.locator("tbody tr:visible td:nth-child(3)").evaluate_all(
            "cells => cells.map(c => Number(c.dataset.sortValue))")
        assert rates == sorted(rates) and len(rates) >= 4
        history.locator("summary").click()
        hide_rate = history.locator(".pos-table-column-list input").nth(1)
        hide_rate.uncheck()
        expect(history.locator("th").nth(2)).to_be_hidden()
        hide_rate.check()
        expect(history.locator("th").nth(2)).to_be_visible()

        go("supplier-payables")
        shell = page.locator(".pos-table-shell").filter(has=page.locator("#supplier-invoices"))
        shell.locator("input[type=search]").fill("DEMO-SAR-100")
        expect(shell.locator("tbody tr:visible")).to_have_count(1)
        assert shell.locator("tbody tr:visible a").count() == 1
        invoice = shell.locator("tbody tr:visible a").get_attribute("href")
        go(urlparse(invoice).path.lstrip("/"))
        expect(page.locator("#supplier-payment-history tbody a[href*='/voucher/']").first).to_be_visible()
        assert page.locator("form[id^=supplier-reversal-] input[name=request_key]").count() == 1

        go("fx-retail?tab=sources")
        shell = page.locator(".pos-table-shell").filter(has=page.locator("#fx-candidate-table"))
        first = shell.locator('input[name="items[]"]').first
        first.check()
        picked = first.input_value()
        shell.locator("input[type=search]").fill("no-such-qa-product")
        expect(shell.locator("tbody tr:visible")).to_have_count(0)
        form = page.locator("#fx-preview-form")
        assert form.evaluate("f => new FormData(f).getAll('items[]')") == [picked]
        column_toggle = shell.locator("summary")
        column_toggle.click()
        shell.locator(".pos-table-column-list input").first.uncheck()
        assert form.evaluate("f => new FormData(f).getAll('items[]')") == [picked]
        expect(form.locator("output")).to_have_text("1")
        expect(form.locator('button[type="submit"]')).to_be_enabled()
        assert not errors, (width, errors)
        print(f"PASS RTL {width}px: Items, Customers, receivables, supplier actions, searchable FX history, repricing form", flush=True)

        if width == 1440:
            page.evaluate("""() => {
                const rows = Array.from({length: 32}, (_, i) => '<tr><td>' +
                    (i + 1) + '</td><td><input type="checkbox" name="choice[]" value="' +
                    (i + 1) + '"></td></tr>');
                document.querySelector('main')?.remove();
                document.body.insertAdjacentHTML('beforeend', '<form id="qa-form"><table data-pos-grid="local" id="qa-grid">' +
                    '<thead><tr><th>Number</th><th data-pos-nosort>Choice</th></tr></thead><tbody>' + rows.join('') + '</tbody></table></form>');
            }""")
            page.add_script_tag(url=f"{url}/js/pos-tables.js")
            form = page.locator("#qa-form")
            expect(form.locator("tbody tr:visible")).to_have_count(15)
            form.locator('input[value="1"]').check()
            form.locator(".pos-table-steps button").nth(1).click()
            expect(form.locator("tbody tr:visible").first.locator("td").first).to_have_text("16")
            form.locator('input[value="16"]').check()
            assert form.evaluate("f => new FormData(f).getAll('choice[]')") == ["1", "16"]
            page.emulate_media(media="print")
            expect(form.locator("tbody tr:visible")).to_have_count(32)
            expect(form.locator(".pos-table-toolbar")).to_be_hidden()
            print("PASS 32-row paging, selections across pages and complete print data", flush=True)
        page.close()
    browser.close()
