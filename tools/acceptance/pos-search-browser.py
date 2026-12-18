#!/usr/bin/env python3
"""Search-regression checks on the Arabic demo database, without completing sales or receipts."""
import os
import re
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")


def route(page, path):
    response = page.goto(f"{base}/{path}")
    assert response and response.ok, (path, response and response.status, page.url, page.title())


def check_hint(page, selector, target=None):
    field = page.locator(selector)
    expect(field).to_have_class(re.compile(r"\bui-autocomplete-input\b"))
    expect(field).to_be_visible()
    hint = field.get_attribute("placeholder")
    assert hint and hint.strip(), selector
    expect(field).to_have_value("")
    field.focus()
    field.blur()
    expect(field).to_have_value("")
    if target:
        posts = []

        def watch(request):
            if request.method == "POST" and urlsplit(request.url).path.endswith(target):
                posts.append(request)

        page.on("request", watch)
        field.press("Enter")
        page.wait_for_timeout(150)
        page.remove_listener("request", watch)
        assert not posts, f"Empty search submitted to {target}"
    field.fill("بحث تجريبي")
    field.blur()
    expect(field).to_have_value("بحث تجريبي")
    field.click()
    expect(field).to_have_value("بحث تجريبي")
    field.clear()
    field.blur()
    expect(field).to_have_value("")
    assert field.get_attribute("placeholder") == hint


def choose(page, selector, term, result):
    field = page.locator(selector)
    expect(field).to_have_class(re.compile(r"\bui-autocomplete-input\b"))
    field.fill(term)
    match = page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text=result).first
    expect(match).to_be_visible()
    match.click()


def add_barcode(page, path):
    page.locator("#item").fill("2000000000015")
    with page.expect_response(lambda r: r.request.method == "POST" and urlsplit(r.url).path.endswith(path)) as response:
        page.locator("#item").press("Enter")
    assert response.value.ok
    expect(page.locator("#cart_contents")).to_contain_text("حليب مستورد")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    for width in (390, 1280):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda entry: entry.continue_() if entry.request.url.startswith(base + "/") else entry.abort())
        page = context.new_page()
        page.goto(f"{base}/login")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"), wait_until="load")
        expect(page.locator(".wrapper")).to_be_visible()

        route(page, "sales")
        check_hint(page, "#item", "/sales/add")
        check_hint(page, "#customer", "/sales/selectCustomer")
        add_barcode(page, "/sales/add")
        choose(page, "#customer", "أحمد", "أحمد")
        expect(page.locator("#remove_customer_button")).to_be_visible()

        route(page, "receivings")
        check_hint(page, "#item", "/receivings/add")
        check_hint(page, "#supplier", "/receivings/selectSupplier")
        add_barcode(page, "/receivings/add")
        choose(page, "#supplier", "الألبان", "الألبان")
        expect(page.locator("#remove_supplier_button")).to_be_visible()

        route(page, "expenses")
        page.locator('[data-href="expenses/view"]').click()
        check_hint(page, "#supplier_name")
        choose(page, "#supplier_name", "الألبان", "الألبان")
        assert page.locator("#supplier_id").input_value().isdigit()
        supplier = page.locator("#supplier_name").input_value()
        assert "الألبان" in supplier
        page.locator("#supplier_name").blur()
        expect(page.locator("#supplier_name")).to_have_value(supplier)
        page.locator("#remove_supplier_button").click()
        expect(page.locator("#supplier_name")).to_have_value("")
        expect(page.locator("#supplier_id")).to_have_value("")

        for path in ("sales/manage", "items", "customers", "suppliers"):
            route(page, path)
            field = page.locator(".bootstrap-table .search input")
            expect(field).to_be_visible()
            assert field.get_attribute("placeholder") == "بحث", path
            expect(field).to_have_value("")
            field.focus()
            field.blur()
            expect(field).to_have_value("")
            if path == "items":
                field.fill("2000000000015")
                expect(page.locator("#table tbody tr")).to_have_count(1)
                expect(page.locator("#table tbody")).to_contain_text("حليب مستورد")

        route(page, "customers/receivables")
        expect(page.locator("#debt-search")).to_have_value("")
        route(page, "quick_receipts")
        expect(page.locator("#quick-item-search")).to_have_value("")
        expect(page.locator("#quick-supplier-search")).to_have_value("")
        print(f"PASS {width}px: sales, receiving, expense and table searches", flush=True)
        context.close()
    browser.close()
