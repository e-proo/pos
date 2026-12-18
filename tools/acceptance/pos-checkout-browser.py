#!/usr/bin/env python3
"""Arabic register acceptance. Run only against a disposable, seeded ospos_demo."""
import os
import re
from decimal import Decimal
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")
assert os.environ.get("POS_CHECKOUT_DISPOSABLE") == "ospos_demo"


def add(page):
    page.goto(f"{base}/sales")
    field = page.locator("#item")
    expect(field).to_have_class(re.compile(r"ui-autocomplete-input"))
    assert "sale_invoice" not in page.locator('[name=mode] option').evaluate_all("(els) => els.map(e => e.value)")
    field.fill("2000000000015")
    field.press("Enter")
    page.wait_for_load_state("load")
    expect(page.locator("#pos-checkout")).to_be_visible()
    expect(page.locator("#cart_contents")).to_contain_text("حليب مستورد")
    expect(page.locator("[data-checkout-submit]:visible")).to_have_count(1)


def finish(page):
    with page.expect_request(lambda r: r.method == "POST" and r.url.endswith("/sales/complete")) as request:
        page.locator("[data-checkout-submit]:visible").click()
    expect(page.locator("#receipt_wrapper_58")).to_be_visible()
    receipt = page.locator("#sale_id").inner_text()
    return int(re.search(r"POS\s+(\d+)", receipt)[1]), request.value.post_data


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    sales = []
    for width in (390, 1280):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda entry: entry.continue_() if entry.request.url.startswith(base + "/") else entry.abort())
        page = context.new_page()
        response = page.goto(f"{base}/login")
        assert response.ok
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        expect(page.locator(".wrapper")).to_be_visible()

        add(page)
        panel = page.locator("#pos-checkout")
        due = int(Decimal(panel.get_attribute("data-cash-total")))
        expect(page.locator("#checkout-amount")).to_have_value("")
        exact, payload = finish(page)
        assert "checkout_intent=pay" in payload
        saved = page.request.post(f"{base}/sales/complete", data=payload, headers={"Content-Type": "application/x-www-form-urlencoded"})
        assert saved.ok and (f"POS {exact}" in saved.text()), "same request should return same receipt"
        altered = payload.replace("checkout_amount=&", "checkout_amount=1&")
        assert altered != payload
        assert "receipt_wrapper_58" not in page.request.post(
            f"{base}/sales/complete", data=altered, headers={"Content-Type": "application/x-www-form-urlencoded"}
        ).text()

        add(page)
        page.locator("#checkout-amount").fill(str(due + 50))
        expect(page.locator("#checkout-feedback")).to_contain_text("الباقي للعميل")
        cash, _ = finish(page)
        expect(page.locator(".totals_58").last).to_contain_text("الباقي للعميل")

        add(page)
        page.locator("#checkout-method").select_option("bank")
        page.locator("#checkout-amount").fill(str(due + 50))
        expect(page.locator("[data-checkout-submit]:visible")).to_be_disabled()
        page.locator("#checkout-amount").clear()
        bank, bank_payload = finish(page)
        assert parse_qs(bank_payload)["checkout_method"] == ["bank"]

        add(page)
        page.locator("#checkout-amount").fill("٥٠")
        expect(page.locator("#checkout-credit-options")).to_be_visible()
        expect(page.locator("[data-checkout-submit]:visible")).to_be_disabled()
        form = page.locator("#buttons_form").evaluate(
            "(f) => Object.fromEntries(new FormData(f))"
        )
        for intent, error in (("pay", "أكمل الدفع"), ("credit", "العميل")):
            form["checkout_intent"] = intent
            rejected = page.request.post(f"{base}/sales/complete", form=form)
            assert error in rejected.text() and 'id="receipt_wrapper_58"' not in rejected.text()
        name = page.locator("#customer")
        expect(name).to_have_class(re.compile(r"ui-autocomplete-input"))
        name.fill("أحمد")
        result = page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text="أحمد").first
        expect(result).to_be_visible()
        result.click()
        expect(page.locator("#remove_customer_button")).to_be_visible()
        expect(page.locator("#checkout-amount")).to_have_value("٥٠")
        expect(page.locator("[data-checkout-submit]:visible")).to_be_disabled()
        page.locator("#checkout-credit-confirm").check()
        partial, partial_payload = finish(page)
        assert parse_qs(partial_payload)["checkout_intent"] == ["credit"]
        expect(page.locator(".totals_58").last).to_contain_text("المتبقي على الحساب")
        expect(page.get_by_role("link", name="الفاتورة التفصيلية")).to_be_visible()
        page.goto(f"{base}/sales/receipt/{partial}?compact=1")
        expect(page.locator(".totals_58").last).to_contain_text("المتبقي على الحساب")

        add(page)
        page.locator("#checkout-full-credit").click()
        name = page.locator("#customer")
        expect(name).to_have_class(re.compile(r"ui-autocomplete-input"))
        name.fill("أحمد")
        result = page.locator(".ui-autocomplete:visible .ui-menu-item").filter(has_text="أحمد").first
        expect(result).to_be_visible()
        result.click()
        expect(page.locator("#checkout-amount")).to_have_value("0")
        page.locator("#checkout-credit-confirm").check()
        credit, _ = finish(page)

        add(page)
        page.locator("#checkout-other-payments summary").click()
        bank_label = page.locator("#checkout-method option[value=bank]").inner_text()
        page.locator("#payment_types").select_option(label=bank_label, force=True)
        page.locator("#amount_tendered:enabled").fill("50")
        with page.expect_response(lambda r: r.request.method == "POST" and r.url.endswith("/sales/addPayment")):
            page.locator("#add_payment_button").click()
        expect(page.locator("#pos-checkout")).to_have_attribute("data-paid", re.compile(r"^50(?:[.]0+)?$"))
        split, _ = finish(page)

        add(page)
        base_mode = page.locator('[name=mode]').evaluate("e => [...e.options].map(o => o.value)")
        assert "return" in base_mode and "sale_quote" in base_mode
        form = page.locator("#buttons_form").evaluate("(f) => Object.fromEntries(new FormData(f))")
        form["checkout_review"] = "a" * 64
        stale = page.request.post(f"{base}/sales/complete", form=form)
        assert "تغيّرت تفاصيل البيع" in stale.text()
        page.once("dialog", lambda dialog: dialog.accept())
        page.locator("#cancel_sale_button").click()
        expect(page.locator("#pos-checkout")).to_have_count(0)

        sales.extend((exact, cash, bank, partial, credit, split))
        print(f"PASS {width}px: exact cash, change, bank transfer, split tender, explicit credit, missing customer, full credit, compact reprint, duplicate and stale submit", flush=True)
        context.close()
    print("Completed sale IDs:", ",".join(map(str, sales)), flush=True)
