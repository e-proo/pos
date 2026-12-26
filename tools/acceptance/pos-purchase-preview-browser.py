#!/usr/bin/env python3
"""Browser acceptance for inline YER/SAR/USD receiving on a seeded disposable installation."""
import os
import re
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
    for width, curr, barcode, party, price, rate, cost in (
        (390, "SAR", "2000000000015", "الألبان", "٠٫٧٠", 450, 315),
        (1280, "USD", "2000000000039", "الزيوت", "2", 1450, 2900),
        (390, "YER", "2000000000022", "المحلي", "700", 1, 700),
    ):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        page.set_default_timeout(12000)
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(f"{base}/login")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))
        page.goto(f"{base}/receivings")

        def add(code, count):
            item = page.locator("#item")
            item.fill(code)
            item.press("Enter")
            expect(page.locator("[data-pos-purchase-row]")).to_have_count(count)

        def supplier(name):
            page.locator("#supplier").fill(name)
            page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text=name).first.click()
            expect(page.locator("#remove_supplier_button")).to_be_visible()

        add(barcode, 1)
        supplier(party)
        row = page.locator("[data-pos-purchase-row]").filter(has_text=barcode)
        base_cost = row.locator('input[name="price"]')
        old_cost = base_cost.input_value()
        expect(base_cost).to_be_visible()
        currency = page.locator("#purchase-currency")
        def assert_total_on_one_line(locator):
            assert locator.evaluate("""el => {
                const range = document.createRange();
                range.selectNodeContents(el);
                return new Set(Array.from(range.getClientRects(), rect => rect.top)).size === 1;
            }"""), locator.inner_text()

        if width >= 768:
            assert_total_on_one_line(page.locator(".recv-total-heading"))

        if curr == "YER":
            assert_total_on_one_line(row.locator(".is-total [data-purchase-legacy]"))
        currency.select_option(curr)
        ref = "INLINE-" + curr + "-" + uuid4().hex[:8]
        page.locator('[name="purchase_invoice_reference"]').fill(ref)
        if not page.locator("#comment").is_visible():
            page.locator("#recv-notes summary").click()
        page.locator("#comment").fill("احتفظ بمسودة الاستلام")
        expect(page.locator("#purchase-invoice-fields [name^='purchase_unit_price']")).to_have_count(0)
        expect(base_cost).to_be_visible()

        if curr == "YER":
            expect(row.locator("[data-purchase-foreign]")).to_be_hidden()
            base_cost.fill(price)
            base_cost.press("Tab")
            expect(row.locator('[name="price"][value="700"]')).to_have_count(1)
            expect(page.locator('[name="purchase_invoice_reference"]')).to_have_value(ref)
            expect(page.locator("#comment")).to_have_value("احتفظ بمسودة الاستلام")
            total = "700"
        else:
            inline = row.locator("[data-purchase-input]")
            expect(inline).to_be_visible()
            inline.fill(price)
            expect(row.locator("[data-purchase-cart-cost]")).to_have_text(f"{cost} YER")
            expect(row.locator("[data-purchase-cart-total]")).to_have_text(f"{cost} YER")
            assert_total_on_one_line(row.locator("[data-purchase-cart-total]"))
            expect(page.locator("[data-purchase-status]")).to_contain_text(f"1 {curr} = {rate} YER")
            expect(base_cost).to_have_value(old_cost)
            finger = page.locator('[name="purchase_preview_fingerprint"]')
            expect(finger).to_have_value(re.compile(r"^[0-9a-f]{64}$"))
            first = finger.input_value()
            if curr == "SAR":
                second_barcode = "2000000000022"
                add(second_barcode, 2)
                second = page.locator("[data-pos-purchase-row]").filter(has_text=second_barcode)
                expect(second.locator("[data-purchase-input]")).to_have_value("")
                expect(row.locator("[data-purchase-comparison]")).to_be_visible()
                expect(finger).to_have_value("")
                second.locator("[data-purchase-input]").fill("1")
                expect(finger).to_have_value(re.compile(r"^[0-9a-f]{64}$"))
                row.locator("[data-purchase-apply]").click()
                expect(base_cost).to_have_value(str(cost))
                notice = row.locator("[data-purchase-applied]")
                expect(notice).to_be_visible()
                expect(notice).to_be_hidden(timeout=4500)
                expect(base_cost).to_have_value(str(cost))
                expect(row.locator('[name^="purchase_reference_cost"]')).to_have_value(re.compile(rf"^{cost}(?:\.0+)?$"))
                quantity = row.locator('[name="quantity"]')
                quantity.fill("2")
                quantity.press("Tab")
                expect(row.locator('[name="quantity"][value="2"]')).to_have_count(1)
                expect(inline).to_have_value(price)
                expect(notice).to_be_hidden()
                expect(row.locator('[name^="purchase_reference_cost"]')).to_have_value(re.compile(rf"^{cost}(?:\.0+)?$"))
                expect(page.locator("#comment")).to_have_value("احتفظ بمسودة الاستلام")
                expect(row.locator("[data-purchase-cart-total]")).to_have_text("630 YER")
                finger.evaluate("(el, v) => { el.value = v; }", first)
                with page.expect_response(lambda r: urlsplit(r.url).path.endswith("/receivings/complete")) as stale:
                    page.locator("#finish_receiving_button").click()
                assert stale.value.status == 409
                expect(page.locator('[name="purchase_invoice_reference"]')).to_have_value(ref)
                expect(finger).to_have_value(re.compile(r"^[0-9a-f]{64}$"))
                details = row.locator("[data-purchase-adjustments]")
                details.locator("summary").click()
                details.locator('[name^="purchase_discount_type"]').select_option("rate")
                details.locator('[name^="purchase_discount["]').fill("10")
                details.locator('[name^="purchase_charges"]').fill("0.2")
                expect(row.locator("[data-purchase-cart-cost]")).to_have_text("328.5 YER")
                expect(row.locator("[data-purchase-applied]")).to_be_hidden()
                row.locator("[data-purchase-apply]").click()
                total = "1107"
            else:
                total = "2900"
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 2")
            expect(page.locator("[data-purchase-invoice-total]")).to_contain_text(f"{total} YER")

        page.locator("#finish_receiving_button").click()
        receipt = page.locator("#purchase-invoice-snapshot")
        expect(receipt).to_contain_text(ref)
        expect(receipt).to_contain_text(f"{total}.0000 YER")
        if curr != "YER":
            page.goto(f"{base}/receivings")
            add(barcode, 1)
            supplier(party)
            currency.select_option(curr)
            expect(row.locator("[data-purchase-input]")).to_have_value("0.7" if curr == "SAR" else "2")
            # The applied value is now catalog cost; the USD line was left at its old cost.
            expect(base_cost).to_have_value("328.5" if curr == "SAR" else old_cost)
            currency.select_option("YER")
            expect(row.locator("[data-purchase-foreign]")).to_be_hidden()
        if curr == "YER":
            page.goto(f"{base}/items")
            page.locator('button[data-href="items/view"]').click()
            editor = page.locator("#item_form")
            editor.locator("#cost_price").fill("150")
            editor.locator("#fx_card_currency").select_option("SAR")
            editor.locator("#fx_card_cost").fill("٠٫٧٠")
            output = editor.locator("#fx_card_result")
            expect(output).to_contain_text("315")
            expect(output).to_contain_text("150")
            expect(editor.locator("#cost_price")).to_have_value("150")
            editor.locator("#fx_card_apply").click()
            expect(editor.locator("#cost_price")).to_have_value("315")
            expect(editor.locator("#fx_card_applied")).to_be_visible()
            expect(output).to_contain_text("تطابق")
            expect(editor.locator("#fx_card_apply")).to_be_hidden()
            editor.locator("#fx_card_currency").select_option("USD")
            expect(output).to_contain_text("1,015")
            print("PASS 390px item card: RTL comparison reacts to catalog cost and currency", flush=True)
        assert not errors, errors
        context.close()
        print(f"PASS {width}px {curr}: inline costs, draft retention, posted invoice and supplier price reuse", flush=True)
    browser.close()
