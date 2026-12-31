#!/usr/bin/env python3
"""Payment controls and missing-asset fallback, against a disposable seeded POS only."""
import os
import re
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

h = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db = h["base"], h["schema"], h["db"]
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname == "127.0.0.1"
assert os.environ.get("POS_CHECKOUT_DISPOSABLE") == schema
assert schema == "ospos_demo" or schema.startswith("pos_")
assert db("SELECT DATABASE()") == [[schema]]
settings = dict(db("SELECT `key`,value FROM T_app_config WHERE `key` IN ('sale_tender_bank_enabled','sale_tender_check_enabled')"))
bank = settings.get("sale_tender_bank_enabled", "1") == "1"
check = settings.get("sale_tender_check_enabled", "1") == "1"


def add_item(page):
    page.goto(base + "/login")
    page.fill("#input-username", os.environ["POS_TEST_USERNAME"])
    page.fill("[name=password]", os.environ["POS_TEST_PASSWORD"])
    page.click("#submit-button")
    expect(page.locator(".wrapper")).to_be_visible()
    page.goto(base + "/sales")
    page.fill("#item", "2000000000015")
    page.press("#item", "Enter")
    expect(page.locator("#pos-checkout")).to_be_visible()


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
        args=["--no-sandbox", "--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking"],
    )
    context = browser.new_context(viewport={"width": 1267, "height": 820}, service_workers="block")
    context.route("**/*", lambda route: route.continue_() if route.request.url.startswith((base + "/", "blob:", "data:")) else route.abort())
    page = context.new_page()
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    add_item(page)
    expect(page.locator("#pos-checkout")).to_have_attribute("data-pos-checkout-ready", "1")
    expect(page.locator(".pos-sale-payment-choices button")).to_have_count(4 if bank else 3)
    expect(page.locator("#checkout-full-credit")).to_be_visible()
    expect(page.locator("#checkout-other-payments")).not_to_have_attribute("open", "")
    expect(page.locator('[data-pos-checkout-method="check"]')).to_have_count(0)
    if bank:
        expect(page.locator('[data-pos-checkout-method="bank"]')).to_contain_text("محافظ وبنوك")
        page.click('[data-pos-checkout-method="bank"]')
        expect(page.locator("#checkout-method")).to_have_value("bank")
        expect(page.locator("#checkout-amount-label")).to_contain_text("المحفظة أو البنك")
    else:
        expect(page.locator('[data-pos-checkout-method="bank"]')).to_have_count(0)
    page.click("#checkout-full-credit")
    expect(page.locator("#checkout-full-credit")).to_have_attribute("aria-pressed", "true")
    expect(page.locator("#checkout-amount")).to_have_value("0")
    expect(page.locator(".pos-sale-primary-finish")).to_be_disabled()
    expect(page.locator("#customer")).to_be_focused()
    page.click('[data-pos-checkout-method="cash"]')
    expect(page.locator("#checkout-amount")).to_have_value("")
    expect(page.locator(".pos-sale-primary-finish")).to_be_enabled()
    expect(page.locator("#checkout-full-credit")).to_have_attribute("aria-pressed", "false")
    page.click("[data-pos-checkout-more]")
    expect(page.locator("#checkout-other-payments")).to_have_attribute("open", "")
    expect(page.locator("#payment_types option").filter(has_text="شيك")).to_have_count(int(check))
    page.click("[data-pos-checkout-more]")
    expect(page.locator("#checkout-other-payments")).not_to_have_attribute("open", "")
    for width, height in ((1920, 1040), (1267, 740), (768, 1024), (390, 844), (320, 740)):
        page.set_viewport_size({"width": width, "height": height})
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
        assert page.locator(".pos-sale-payment-choices").evaluate("(el) => el.scrollWidth <= el.clientWidth + 1")
        if os.environ.get("POS_SALES_WORKSPACE_OUTPUT") and width in (1267, 390):
            page.locator("#overall_sale").screenshot(path=str(Path(os.environ["POS_SALES_WORKSPACE_OUTPUT"]) / f"payment-{width}.png"))
    assert not errors, errors
    print(f"PASS configured choices (bank={bank}, check={check}), direct credit and five widths", flush=True)
    context.close()

    fallback = browser.new_context(viewport={"width": 390, "height": 844}, service_workers="block")
    fallback.route("**/*", lambda route: route.continue_() if route.request.url.startswith((base + "/", "blob:", "data:")) else route.abort())
    page = fallback.new_page()
    page.route("**/js/pos-checkout.js*", lambda route: route.abort())
    add_item(page)
    expect(page.locator("#checkout-method")).to_be_visible()
    expect(page.locator(".pos-sale-payment-choices")).to_be_hidden()
    expect(page.locator("#checkout-other-payments > summary")).to_be_visible()
    method = "bank" if bank else "cash"
    page.select_option("#checkout-method", method)
    assert page.locator("#buttons_form").evaluate('(f) => new FormData(f).get("checkout_method")') == method
    assert re.search(r"\?v=[0-9a-f]{16}$", page.locator("script[src*=pos-checkout]").get_attribute("src"))
    print("PASS missing enhancement preserves native tender and content-versioned asset", flush=True)
    browser.close()
