#!/usr/bin/env python3
"""Exercise the foreign-invoice cost preview and separate retail approval on the seeded demo."""
import os
from urllib.parse import urlsplit
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")
assert os.environ.get("POS_RECEIVING_DISPOSABLE") == "ospos_demo"


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    for width, curr, barcode, party, price, rate in (
        (390, "SAR", "2000000000015", "الألبان", "٠٫٧٠", 450),
        (1280, "USD", "2000000000039", "الزيوت", "2", 1450),
    ):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        page.set_default_timeout(8000)
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(f"{base}/login")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))
        page.goto(f"{base}/receivings")
        item = page.locator("#item")
        item.fill(barcode)
        item.press("Enter")
        row = page.locator("[data-pos-purchase-row]")
        expect(row).to_have_count(1)
        page.locator("#supplier").fill(party)
        page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text=party).first.click()
        expect(page.locator("#remove_supplier_button")).to_be_visible()
        legacy = row.locator('input[name="price"]')
        expect(legacy).to_be_visible()
        page.locator("#purchase-currency").select_option("YER")
        expect(page.locator("[data-purchase-comparison]")).to_be_hidden()
        expect(legacy).to_be_visible()
        page.locator("#purchase-currency").select_option(curr)
        expect(legacy).to_be_hidden()
        ref = "PREVIEW-" + curr + "-" + uuid4().hex[:8]
        page.locator('[name="purchase_invoice_reference"]').fill(ref)
        page.locator("#comment").fill("اترك سعر البيع كما هو")
        line = page.locator("[data-pos-invoice-line]")
        line.locator('[name^="purchase_unit_price"]').fill(price)
        panel = line.locator("[data-purchase-comparison]")
        expect(panel).to_be_visible(timeout=12000)
        expect(page.locator("[data-purchase-status]")).to_contain_text(f"1 {curr} = {rate} YER")
        cost = 315 if curr == "SAR" else 2900
        expect(row.locator("[data-purchase-cart-cost]")).to_have_text(f"{cost} YER")
        expect(panel.locator('[data-comparison-field="new"] dd')).to_have_text(f"{cost} YER")
        expect(panel.locator('[data-comparison-field="delta"] dd')).to_contain_text("+")
        expect(panel.locator("[data-purchase-below]")).to_be_visible()
        expect(panel.locator('[data-comparison-field="suggested"] dd')).to_be_visible()
        original_retail = panel.locator('[data-comparison-field="retail"] dd').inner_text()
        finger = page.locator('[name="purchase_preview_fingerprint"]')
        first = finger.input_value()
        assert len(first) == 64

        # Quantity and net cost use the server cart, including a charge and percentage discount.
        quantity = row.locator('[name="quantity"]')
        quantity.fill("2")
        quantity.press("Tab")
        expect(row.locator('[name="quantity"][value="2"]')).to_have_count(1)
        expect(panel).to_be_visible()
        expect(line.locator('[name^="purchase_unit_price"]')).to_have_value(price)
        expect(page.locator("#comment")).to_have_value("اترك سعر البيع كما هو")
        expect(row.locator("[data-purchase-cart-total]")).to_have_text(f"{cost * 2} YER")
        expect(finger).not_to_have_value(first)
        if curr == "SAR":
            # Model stale data: submit the quantity-1 fingerprint with the quantity-2 cart.
            finger.evaluate("(el, v) => { el.value = v; }", first)
            with page.expect_response(lambda r: urlsplit(r.url).path.endswith("/receivings/complete")) as stale:
                page.locator("#finish_receiving_button").click()
            assert stale.value.status == 409
            expect(page.locator('[name="purchase_invoice_reference"]')).to_have_value(ref)
            expect(panel).to_be_visible()
        line.locator('[name^="purchase_discount_type"]').select_option("rate")
        line.locator('[name^="purchase_discount["]').fill("10")
        line.locator('[name^="purchase_charges"]').fill("0.2")
        new_cost = "328.5" if curr == "SAR" else "2755"
        total = "657" if curr == "SAR" else "5510"
        expect(row.locator("[data-purchase-cart-cost]")).to_have_text(f"{new_cost} YER")
        expect(page.locator("[data-purchase-invoice-total]")).to_contain_text(f"{total} YER")
        page.locator("#finish_receiving_button").click()
        receipt = page.locator("#purchase-invoice-snapshot")
        expect(receipt).to_be_visible()
        expect(receipt).to_contain_text(ref)
        expect(receipt).to_contain_text(f"{total}.0000 YER")

        # Receipt → exact posted line → source and review. The published price is still untouched.
        page.locator("#purchase-price-review a").click()
        selected = page.locator("#fx-invoice-line option:checked")
        expect(selected).to_contain_text(ref)
        expect(page.locator("#fx-kind")).to_have_value("fixed")
        page.locator('button[name="preview_after_source"]').click()
        expect(page.locator("#fx-review-table")).to_be_visible()
        expect(page.locator("#fx-review-table")).to_contain_text(original_retail)
        expect(page.locator("#fx-approve-form button[type=submit]")).to_be_visible()
        assert not errors, errors
        context.close()
        print(f"PASS {width}px {curr}: exact preview, stale guard, posted snapshot, approval stays separate", flush=True)
    browser.close()
