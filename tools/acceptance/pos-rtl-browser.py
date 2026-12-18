#!/usr/bin/env python3
"""Verify shared form and table direction in an isolated, seeded POS instance."""
import os
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")
direction = os.environ.get("POS_TEST_DIRECTION", "rtl")
assert direction in ("rtl", "ltr")


def bounds(locator):
    box = locator.bounding_box()
    assert box, locator
    return box


def check_field(page, control, width, stacked=False):
    field = page.locator(control).filter(visible=True).first
    expect(field).to_be_visible()
    label = field.locator("xpath=ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' form-group ')][1]").locator(".control-label").first
    a, b = bounds(label), bounds(field)
    if stacked or (direction == "rtl" and width <= 575):
        assert a["y"] + a["height"] <= b["y"] + 1, (control, a, b)
    elif direction == "rtl":
        assert a["x"] >= b["x"] + b["width"] - 1, (control, a, b)
    else:
        assert a["x"] + a["width"] <= b["x"] + 1, (control, a, b)


def route(page, path):
    response = page.goto(f"{base}/{path}")
    assert response and response.ok, (path, response)
    expect(page.locator("body")).to_have_css("direction", direction)


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    widths = (320, 390, 768, 1280) if direction == "rtl" else (1280,)
    for width in widths:
        context = browser.new_context(viewport={"width": width, "height": 950}, service_workers="block")
        context.route("**/*", lambda request: request.continue_() if request.request.url.startswith(base + "/") else request.abort())
        page = context.new_page()
        page.goto(f"{base}/login")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))

        for path, field in (
            ("employees", "#first_name"), ("customers", "#first_name"), ("suppliers", "#first_name"),
            ("items", "#name"), ("item_kits", "#name"),
        ):
            route(page, path)
            page.locator(f'[data-href="{path}/view"]').first.click()
            dialog = page.locator(".modal:visible")
            expect(dialog).to_be_visible()
            check_field(dialog, field, width)
            if path in ("employees", "customers", "suppliers"):
                if dialog.locator("input[name=gender]").count():
                    radios = dialog.locator("input[name=gender]")
                    expect(radios).to_have_count(2)
                    for i in range(2):
                        radio = radios.nth(i)
                        label = radio.locator("xpath=..")
                        text = label.evaluate("""el => {
                            const range = document.createRange();
                            range.selectNode(el.lastChild);
                            const b = range.getBoundingClientRect();
                            return {left:b.left, right:b.right};
                        }""")
                        dot = bounds(radio)
                        if direction == "rtl":
                            assert dot["x"] > text["right"], (path, width, dot, text)
                        label.click()
                        expect(radio).to_be_checked()
                phone = dialog.locator("#phone_number")
                if phone.count():
                    expect(phone).to_have_css("direction", "ltr")
                    check_field(dialog, "#phone_number", width)

        route(page, "config")
        page.locator('a[href="#barcode_tab"]').click()
        expect(page.locator("#barcode_tab")).to_be_visible()
        route(page, "reports/specific_employees")
        check_field(page, "#daterangepicker", width, stacked=page.locator("body.pos-modern").count() > 0)

        route(page, "items")
        pager = page.locator(".bootstrap-table .fixed-table-pagination").last
        expect(pager.locator(".pagination-info")).to_be_visible()
        footer, info = bounds(pager), bounds(pager.locator(".pagination-detail"))
        if direction == "rtl":
            assert abs(footer["x"] + footer["width"] - info["x"] - info["width"]) <= 2, (footer, info)
        else:
            assert abs(footer["x"] - info["x"]) <= 2, (footer, info)
        next_page = pager.locator(".page-next a")
        expect(next_page).to_be_visible()
        if direction == "rtl":
            expect(next_page).to_have_accessible_name("الصفحة التالية")
        before = pager.locator(".pagination-info").inner_text()
        next_page.click()
        expect(pager.locator(".pagination-info")).not_to_have_text(before)
        pager.locator(".page-pre a").click()
        expect(pager.locator(".pagination-info")).to_have_text(before)

        print(f"PASS {direction.upper()} {width}px: real forms, radio labels, report filters, and table navigation", flush=True)
        context.close()
    browser.close()
