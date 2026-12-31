#!/usr/bin/env python3
"""Exercise quantity edits and draft-field continuity on an isolated Arabic POS demo."""
import os
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")


def add_item(page, barcode, count):
    item = page.locator("#item")
    item.fill(barcode)
    item.press("Enter")
    expect(page.locator('#cart_contents [name="quantity"]')).to_have_count(count)
    expect(page.locator("#item")).to_have_value("")


def choose(page, selector, term):
    page.locator(selector).fill(term)
    choice = page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text=term).first
    expect(choice).to_be_visible()
    choice.click()


def quantity(page, row, expected):
    field = row.locator('[name="quantity"]')
    field.fill(str(expected))
    field.press("Tab")
    expect(row.locator(f'[name="quantity"][value="{expected}"]')).to_have_count(1)
    expect(page.locator("[data-pos-register-status]")).to_be_hidden()


def stays_on_document(page):
    assert page.evaluate("window.testRegisterContinuity === true"), page.url


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    for width in (390, 1280):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        errors = []
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(f"{base}/login")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))

        page.goto(f"{base}/sales")
        page.evaluate("window.testRegisterContinuity = true")
        add_item(page, "2000000000015", 1)
        first_sale = page.locator(".pos-sale-line").filter(has_text="حليب مستورد")
        page.locator("#checkout-amount").fill("137")
        page.locator("#checkout-method").select_option("bank")
        page.locator("#pos-sale-document-extra > summary").click()
        page.locator("#comment").fill("ملاحظة بيع")
        old_total = page.locator("#pos-checkout").get_attribute("data-total")
        quantity(page, first_sale, 3)
        new_total = page.locator("#pos-checkout").get_attribute("data-total")
        assert float(new_total) > float(old_total), (old_total, new_total)
        expect(page.locator("#checkout-amount")).to_have_value("137")
        expect(page.locator("#checkout-method")).to_have_value("bank")
        expect(page.locator("#comment")).to_have_value("ملاحظة بيع")
        choose(page, "#customer", "أحمد")
        expect(page.locator("#remove_customer_button")).to_be_visible()
        expect(page.locator("#checkout-amount")).to_have_value("137")
        expect(page.locator("#checkout-method")).to_have_value("bank")
        first_sale.locator('[data-pos-quantity="1"]').click()
        expect(first_sale.locator('[name="quantity"][value="4"]')).to_have_count(1)
        first_sale.locator('[data-pos-quantity="-1"]').click()
        expect(first_sale.locator('[name="quantity"][value="3"]')).to_have_count(1)
        expect(page.locator("[data-pos-register-status]")).to_be_hidden()
        expect(page.locator("#checkout-amount")).to_have_value("137")
        stays_on_document(page)

        # An interrupted edit is read back, never automatically submitted a second time.
        interrupted = "**/sales/editItem/*"
        page.route(interrupted, lambda route: route.abort(), times=1)
        first_sale.locator('[name="quantity"]').fill("5")
        first_sale.locator('[name="quantity"]').press("Tab")
        expect(page.locator("[data-pos-register-status]")).to_contain_text("تعذّر تحديث الشاشة")
        expect(first_sale.locator('[name="quantity"][value="3"]')).to_have_count(1)
        expect(page.locator("#checkout-amount")).to_have_value("137")
        quantity(page, first_sale, 4)
        page.locator("#remove_customer_button").click()
        expect(page.locator("#customer")).to_be_visible()
        expect(page.locator("#checkout-amount")).to_have_value("137")
        stays_on_document(page)

        page.goto(f"{base}/receivings")
        page.evaluate("window.testRegisterContinuity = true")
        add_item(page, "2000000000015", 1)
        choose(page, "#supplier", "الألبان")
        expect(page.locator("#remove_supplier_button")).to_be_visible()
        page.locator("#purchase-currency").select_option("SAR")
        page.locator('[name="purchase_invoice_reference"]').fill("DRAFT-SAR")
        page.locator('[name="purchase_invoice_date"]').fill("2020-12-01")
        page.locator("#comment").fill("ملاحظة استلام")
        milk_fields = page.locator('[data-pos-invoice-line]').filter(has_text="حليب مستورد")
        price = milk_fields.locator('[name^="purchase_unit_price"]')
        discount_type = milk_fields.locator('[name^="purchase_discount_type"]')
        charges = milk_fields.locator('[name^="purchase_charges"]')
        price.fill("٠٫٧٠")
        discount_type.select_option("rate")
        charges.fill("1.25")

        first_receipt = page.locator(".pos-stock-register-line").filter(has_text="حليب مستورد")
        previous_total = page.locator("#sale_totals").inner_text()
        quantity(page, first_receipt, 4)
        expect(page.locator("#sale_totals")).not_to_have_text(previous_total)
        expect(page.locator("#purchase-currency")).to_have_value("SAR")
        expect(price).to_have_value("٠٫٧٠")
        expect(discount_type).to_have_value("rate")
        expect(charges).to_have_value("1.25")
        expect(page.locator('[name="purchase_invoice_reference"]')).to_have_value("DRAFT-SAR")
        expect(page.locator("#comment")).to_have_value("ملاحظة استلام")
        add_item(page, "2000000000022", 2)
        expect(price).to_have_value("٠٫٧٠")
        rice_fields = page.locator('[data-pos-invoice-line]').filter(has_text="أرز يمني")
        expect(rice_fields.locator('[name^="purchase_unit_price"]')).to_have_value("")
        rice_row = page.locator(".pos-stock-register-line").filter(has_text="أرز يمني")
        rice_row.locator(".is-delete button").click()
        expect(rice_fields).to_have_count(0)
        expect(price).to_have_value("٠٫٧٠")
        stays_on_document(page)

        # The preview detects a missing rate without ever submitting the receipt.
        expect(page.locator("[data-purchase-status]")).to_contain_text("لا يوجد سعر صرف")
        page.locator("#finish_receiving_button").click()
        stays_on_document(page)
        expect(page.locator("#purchase-currency")).to_have_value("SAR")
        expect(price).to_have_value("٠٫٧٠")
        expect(discount_type).to_have_value("rate")
        expect(charges).to_have_value("1.25")
        expect(page.locator('[name="purchase_invoice_date"]')).to_have_value("2020-12-01")
        expect(page.locator('[name="purchase_invoice_reference"]')).to_have_value("DRAFT-SAR")
        expect(page.locator("#comment")).to_have_value("ملاحظة استلام")

        assert not errors, errors
        context.close()
        print(f"PASS {width}px: sale + receiving draft, recalculation, cart/party actions, validation retry")
    browser.close()
