#!/usr/bin/env python3
"""Real centering, keyboard and discount semantics. Disposable seeded loopback POS only."""
import os
import re
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db = h["base"], h["schema"], h["db"]
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname == "127.0.0.1"
assert schema == "ospos_demo" or schema.startswith("pos_")
assert db("SELECT DATABASE()") == [[schema]]
assert os.environ.get("POS_DISCOUNT_DISPOSABLE") == schema

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
        args=["--no-sandbox", "--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking"],
    )
    context = browser.new_context(viewport={"width": 1267, "height": 820}, service_workers="block")
    context.route("**/*", lambda route: route.continue_() if route.request.url.startswith((base + "/", "blob:", "data:")) else route.abort())
    page = context.new_page()
    errors, edits = [], []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.on("request", lambda request: edits.append(request.post_data) if request.method == "POST" and "/sales/editItem/" in request.url else None)
    page.goto(base + "/login")
    page.fill("#input-username", os.environ["POS_TEST_USERNAME"])
    page.fill("[name=password]", os.environ["POS_TEST_PASSWORD"])
    page.click("#submit-button")
    expect(page.locator(".wrapper")).to_be_visible()
    page.goto(base + "/sales")
    if page.locator("#cancel_sale_button").count():
        page.once("dialog", lambda dialog: dialog.accept())
        page.click("#cancel_sale_button")
        expect(page.locator("#cart_contents .pos-sale-line")).to_have_count(0)
    page.fill("#item", "2000000000015")
    page.press("#item", "Enter")
    expect(page.locator("#cart_contents .pos-sale-line")).to_have_count(1)
    page.click('[data-pos-quantity="1"]')
    expect(page.locator('[name="quantity"]')).to_have_value(re.compile(r"^2(?:\.0+)?$"))
    expect(page.locator("[data-pos-register-status]")).to_be_hidden()

    def total():
        return Decimal(page.locator("#pos-checkout").get_attribute("data-total"))

    original = total()
    trigger = page.locator("[data-pos-discount-line]")
    dialog = page.locator("#pos-sale-discount-dialog")
    value = page.locator("#pos-discount-value")
    unit = Decimal(trigger.get_attribute("data-discount-unit-price"))

    def open_discount():
        trigger.click()
        expect(dialog).to_be_visible()
        expect(value).to_be_focused()

    open_discount()
    expect(dialog).to_contain_text("خصم الصنف")
    expect(page.locator(".pos-sale-modal-actions button").last).to_have_text("إلغاء")
    expect(page.locator("#pos-discount-label")).to_have_text("نسبة مئوية")
    expect(page.locator("#pos-discount-suffix")).to_have_text("%")
    for width, height in ((1920, 1040), (1267, 740), (768, 900), (390, 844), (320, 740)):
        page.set_viewport_size({"width": width, "height": height})
        rect = dialog.bounding_box()
        assert abs(rect["x"] + rect["width"] / 2 - width / 2) <= 2, (width, height, rect)
        assert abs(rect["y"] + rect["height"] / 2 - height / 2) <= 2, (width, height, rect)
        assert rect["width"] <= width - 20 and rect["height"] <= height - 20
        assert dialog.evaluate("(element) => element.scrollWidth <= element.clientWidth + 1")
        if os.environ.get("POS_SALES_WORKSPACE_OUTPUT") and width in (1267,390):
            page.screenshot(path=str(Path(os.environ["POS_SALES_WORKSPACE_OUTPUT"]) / f"discount-{width}.png"), animations="disabled")
        print(f"PASS centered {width}x{height}", flush=True)

    before_edits = len(edits)
    value.fill("101")
    page.click("#pos-discount-apply")
    expect(dialog).to_be_visible()
    expect(page.locator("#pos-discount-error")).to_contain_text("100")
    assert len(edits) == before_edits
    value.fill("-5")
    page.click("#pos-discount-apply")
    expect(page.locator("#pos-discount-error")).to_be_visible()
    assert len(edits) == before_edits
    value.fill("15")
    page.locator(".pos-sale-modal-actions button").last.click()
    expect(dialog).to_be_hidden()
    expect(trigger).to_be_focused()
    assert total() == original and len(edits) == before_edits
    open_discount()
    value.fill("25")
    page.keyboard.press("Escape")
    expect(dialog).to_be_hidden()
    expect(trigger).to_be_focused()
    assert total() == original and len(edits) == before_edits
    print("PASS invalid input, cancel button and Escape leave cart untouched", flush=True)

    page.set_viewport_size({"width":390,"height":844})
    open_discount()
    expect(value).to_have_value(re.compile(r"^0(?:\.0+)?$"))
    value.fill("١٠")
    value.press("Enter")
    expect(dialog).to_be_hidden()
    expect(page.locator("[data-pos-register-status]")).to_be_hidden()
    expect(trigger).to_contain_text("10")
    assert total() == original - unit * Decimal("0.2"), (total(), original, unit)
    assert len(edits) == before_edits + 1
    print("PASS actual percentage discount from Arabic keyboard with Enter", flush=True)

    open_discount()
    page.select_option("#pos-discount-type", "1")
    expect(page.locator("#pos-discount-label")).to_have_text("مبلغ لكل وحدة")
    expect(page.locator("#pos-discount-help")).to_contain_text("كل وحدة")
    expect(page.locator("#pos-discount-suffix")).not_to_have_text("%")
    value.fill(str(unit + 1))
    page.click("#pos-discount-apply")
    expect(page.locator("#pos-discount-error")).to_contain_text("سعر الوحدة")
    assert len(edits) == before_edits + 1
    value.fill("10")
    page.click("#pos-discount-apply")
    expect(dialog).to_be_hidden()
    expect(page.locator("[data-pos-register-status]")).to_be_hidden()
    expect(trigger).not_to_contain_text("%")
    assert total() == original - 20, (total(), original)
    assert len(edits) == before_edits + 2
    assert not errors, errors
    print("PASS actual fixed discount per unit, type-specific label and validation", flush=True)
    browser.close()
