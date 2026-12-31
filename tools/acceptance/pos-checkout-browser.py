#!/usr/bin/env python3
"""Arabic register acceptance. Run only against a disposable, seeded ospos_demo."""
import os
import re
from datetime import datetime
from decimal import Decimal
from zoneinfo import ZoneInfo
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
    expect(page.locator(".thermal-items thead th")).to_have_count(4)
    expect(page.locator(".thermal-product-code").first).to_have_text("2000000000015")
    expect(page.locator(".thermal-grand-total")).to_contain_text("الإجمالي النهائي")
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
        expect(page.locator('[data-pos-checkout-method="bank"]')).to_contain_text("محافظ وبنوك")
        page.locator('[data-pos-checkout-method="bank"]').click()
        expect(page.locator("#checkout-method")).to_have_value("bank")
        expect(page.locator("#checkout-amount-label")).to_contain_text("المحفظة أو البنك")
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
        expect(page.locator("#checkout-full-credit")).to_be_visible()
        expect(page.locator("#checkout-other-payments")).not_to_have_attribute("open", "")
        expect(page.locator('[data-pos-checkout-method="check"]')).to_have_count(0)
        page.locator("#checkout-full-credit").click()
        expect(page.locator("#checkout-full-credit")).to_have_attribute("aria-pressed", "true")
        expect(page.locator('[data-pos-checkout-method="cash"]')).to_have_attribute("aria-pressed", "false")
        expect(page.locator("[data-checkout-submit]:visible")).to_be_disabled()
        page.locator('[data-pos-checkout-method="cash"]').click()
        expect(page.locator("#checkout-amount")).to_have_value("")
        expect(page.locator("#checkout-full-credit")).to_have_attribute("aria-pressed", "false")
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
        page.locator("[data-pos-checkout-more]").click()
        expect(page.locator("#checkout-other-payments")).to_have_attribute("open", "")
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

        # Check the actual daily register as well as its paginated JSON/row refresh.
        today = datetime.now(ZoneInfo("Asia/Aden")).date().isoformat()

        def money(value):
            return Decimal(re.search(r"-?[0-9][0-9,]*(?:\.[0-9]+)?", value)[0].replace(",", ""))

        def daily(*, query=None, filters=None):
            request_params = {"start_date": today, "end_date": today, "limit": 100, "offset": 0}
            request_params.update(query or {})
            if filters is not None:
                request_params["filters[]"] = filters
            response = page.request.get(f"{base}/sales/search", params=request_params)
            assert response.ok, response.status
            return response.json()

        def assert_row(data, expected_type, paid, remaining):
            assert data["operation_type"] == expected_type, data
            assert money(data["amount_due"]) == due and money(data["paid_amount"]) == paid, data
            assert money(data["remaining_amount"]) == remaining, data

        snapshot = daily()
        by_id = {int(row["sale_id"]): row for row in snapshot["rows"]}
        assert_row(by_id[partial], "بيع آجل جزئي", 50, due - 50)
        assert_row(by_id[credit], "بيع آجل بالكامل", 0, due)
        assert_row(by_id[cash], "بيع مباشر", due, 0)
        assert_row(by_id[bank], "بيع مباشر", due, 0)
        assert_row(by_id[split], "بيع مباشر", due, 0)
        assert credit not in {int(row["sale_id"]) for row in daily(filters="only_cash")["rows"]}
        assert {partial, credit} <= {int(row["sale_id"]) for row in daily(filters="only_due")["rows"]}

        single = daily(query={"search": str(partial), "limit": 1, "sort": "paid_amount"})
        assert single["total"] == len(single["rows"]) == 1
        assert money(single["page_summary"]["paid_amount"]) == 50
        assert money(single["page_summary"]["remaining_amount"]) == due - 50
        assert daily(query={"search": "not-a-real-customer"})["page_summary"] is None

        collection = page.goto(f"{base}/collections/collect/{partial}")
        assert collection.ok
        token = page.locator('input[name="request_key"]').input_value()
        form = page.locator('form:has(input[name="request_key"])')
        payload = form.evaluate("(f) => Object.fromEntries(new FormData(f))")
        payload.update({"request_key": token, "amount": "25"})
        collected = page.request.post(f"{base}/collections/collect/{partial}", form=payload)
        assert collected.ok, collected.status
        updated = daily(query={"search": str(partial)})["rows"][0]
        assert_row(updated, "بيع آجل جزئي", 75, due - 75)

        # A payment after the sale does not turn a full-credit sale into partial credit.
        collection = page.goto(f"{base}/collections/collect/{credit}")
        assert collection.ok
        form = page.locator('form:has(input[name="request_key"])')
        payload = form.evaluate("(f) => Object.fromEntries(new FormData(f))")
        payload.update({"amount": str(due)})
        collected = page.request.post(f"{base}/collections/collect/{credit}", form=payload)
        assert collected.ok, collected.status
        refreshed = page.request.get(f"{base}/sales/row/{credit}")
        assert refreshed.ok
        assert_row(refreshed.json(), "بيع آجل بالكامل", due, 0)
        assert_row(daily(query={"search": str(credit)})["rows"][0], "بيع آجل بالكامل", due, 0)

        page.goto(f"{base}/sales/manage?start_date={today}&end_date={today}")
        expect(page.locator("#table thead")).to_contain_text("نوع العملية")
        expect(page.locator("#table thead")).to_contain_text("المدفوع حتى الآن")
        expect(page.locator("#table tbody")).to_contain_text("بيع آجل بالكامل")
        expect(page.locator("#daily-sales-page-summary")).to_be_visible()
        expect(page.locator("#payment_summary")).to_contain_text("صافي المقبوضات للفترة")
        print(f"PASS {width}px: daily sales types, net tenders, page totals, filters, collections, row refresh and rendered table", flush=True)

        sales.extend((exact, cash, bank, partial, credit, split))
        print(f"PASS {width}px: exact cash, change, bank transfer, split tender, explicit credit, missing customer, full credit, compact reprint, duplicate and stale submit", flush=True)
        context.close()
    print("Completed sale IDs:", ",".join(map(str, sales)), flush=True)
