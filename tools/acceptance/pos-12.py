#!/usr/bin/env python3
"""POS-12 browser/HTTP acceptance on the isolated, five-sale pos-phase2 fixture."""
import os
import re
from datetime import date, timedelta
from html import unescape
from pathlib import Path
from runpy import run_path

from playwright.sync_api import expect, sync_playwright

fixture = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db, check = (fixture[key] for key in ("base", "schema", "db", "check"))
check(fixture["urlsplit"](base).hostname in {"127.0.0.1", "localhost"}
      and re.fullmatch(r"(?:pos|ospos)[a-z0-9_]*(?:acceptance|test)[a-z0-9_]*", schema)
      and db("SELECT DATABASE()") == [[schema]], "POS-12 exact loopback disposable database")
check(db("SELECT COUNT(*) FROM T_sales") == [["5"]]
      and db("SELECT COUNT(*) FROM T_customer_collection_followup_events") == [["0"]], "POS-12 clean phase 2 fixture")
check(db("SELECT person_id FROM T_grants WHERE permission_id='collection_followup_edit'") == [["1"]],
      "POS-12 migration grants editing to the default admin only")

customer, today = db("SELECT customer_id, DATE(opened_at) FROM T_customer_receivables WHERE sale_id=2")[0]
tomorrow = (date.fromisoformat(today) + timedelta(days=1)).isoformat()
yesterday = (date.fromisoformat(today) - timedelta(days=1)).isoformat()
path = f"/customers/collectionFollowup/{customer}"
queue = "/customers/collectionQueue"
tables = ("sales", "sales_payments", "item_quantities", "customer_receivables",
          "customer_receivable_due_changes", "customer_collection_receipts", "customer_return_credits")

def financial_snapshot():
    return db("CHECKSUM TABLE " + ", ".join("T_" + table for table in tables))

def login(browser, profile):
    context = browser.new_context(**profile, service_workers="block")
    context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
    page = context.new_page()
    page.goto(base + "/login")
    page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
    page.locator("input[name=password]").fill(os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
    with page.expect_response(lambda r: r.url == base + "/login" and r.request.method == "POST"):
        page.locator("button[type=submit],input[type=submit]").first.click()
    return context, page

def token_on(page, form):
    csrf = page.locator(f"{form} input[name*=csrf]").first
    return {csrf.get_attribute("name"): csrf.input_value()}

def save(context, page, values, form="#collection-record"):
    return context.request.post(base + path, form=values | token_on(page, form), max_redirects=0)

def show_filter(page, key):
    page.goto(base + queue)
    page.locator("#collection-filter").select_option(key)
    page.locator("form:has(#collection-filter) button").click()
    expect(page).to_have_url(re.compile("collectionQueue.*filter=" + key))
    page.wait_for_load_state("load")

def listed(page):
    return page.locator(f'#collection-queue a[href$="{path}"]').count() == 1

baseline = financial_snapshot()
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"), args=[
        "--no-zygote", "--disable-dev-shm-usage", "--disable-breakpad", "--disable-crash-reporter",
        "--disable-background-networking", "--no-proxy-server",
        "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1",
    ])
    anon = browser.new_context()
    check(anon.request.get(base + path, max_redirects=0).status in (302, 303, 401, 403)
          and anon.request.get(base + queue, max_redirects=0).status in (302, 303, 401, 403),
          "POS-12 anonymous history and queue access denied")
    anon.close()
    context, page = login(browser, {"viewport": {"width": 1366, "height": 900}})
    page.goto(base + "/customers")
    page.locator('#customer-destinations a[href$="/customers/receivables"]').click()
    page.locator(f'#receivables-table tbody a[href$="/customers/statement/{customer}"]').click()
    page.locator(f'#customer-destinations a[href$="{path}"]').click()
    expect(page).to_have_url(base + path)
    card = context.request.get(base + f"/customers/view/{customer}")
    check(card.ok and path in unescape(card.text()), "POS-12 customer card and statement expose the internal history link")
    check("no-store" in context.request.get(base + path).headers["cache-control"], "POS-12 private history is not cacheable")
    form = page.locator("#collection-record")
    form.locator("[name=channel]").select_option("phone")
    form.locator("[name=outcome]").select_option("promised")
    form.locator("[name=note]").fill("POS12-CANARY <script>document.title='bad'</script>")
    form.locator("[name=next_on]").fill(today)
    form.locator("[name=promise_on]").fill(tomorrow)
    form.locator("[name=promise_amount]").fill("250.25")
    form.locator("button[type=submit]").click()
    expect(page.locator('article[data-revision="1"]')).to_be_visible()
    check("/collectionFollowup/" in page.url and db("SELECT revision,contact_employee_id,promise_amount FROM T_customer_collection_followups")
          == [["1", "1", "250.25"]], "POS-12 real browser records contact and exact optional promise")
    check(page.locator("main script:has-text('document.title=')").count() == 0
          and "POS12-CANARY <script>" in page.locator(".collection-internal article[data-revision]").inner_text(), "POS-12 internal note rendered as escaped text")
    check(db("SELECT actor_id,event_type,LENGTH(actor_name)>0 FROM T_customer_collection_followup_events")
          == [["1", "record", "1"]], "POS-12 server actor, name and event preserved")

    show_filter(page, "due")
    check(listed(page), "POS-12 today's open follow-up is due")
    for query, expected, label in [
        ("filter=today&q=TEST-P1&outcome=promised", True, "today, customer and promise filters intersect"),
        ("filter=unscheduled&q=TEST-P1", False, "dated follow-up excluded by unscheduled filter"),
        ("filter=today&q=TEST-P1&outcome=disputed", False, "different outcome excluded"),
        ("filter=today&q=POS43-UNKNOWN", False, "different customer excluded"),
    ]:
        check(page.goto(base + queue + "?" + query).ok and listed(page) == expected
              and "POS12-CANARY" not in page.content(), "POS-43 " + label + "; notes remain private")

    show_filter(page, "overdue")
    check(not listed(page), "POS-12 today's date is not overdue")

    page.goto(base + path)
    incoming = {"action": "revise", "revision": "1", "channel": "whatsapp", "outcome": "reached",
                "note": "CORRECTED", "next_on": yesterday, "promise_on": tomorrow,
                "promise_amount": "250.25", "reason": "POS12-audit correction", "employee_id": "999999"}
    missing = context.request.post(base + path, form=incoming, max_redirects=0)
    check(missing.status >= 300 and db("SELECT revision FROM T_customer_collection_followups") == [["1"]],
          "POS-12 CSRF prevents missing-token mutation")
    page.goto(base + path)
    saved = save(context, page, incoming, "#collection-revise")
    check(saved.status == 303 and db("SELECT revision,actor_id,event_type FROM T_customer_collection_followup_events ORDER BY revision")
          == [["1", "1", "record"], ["2", "1", "revise"]], "POS-12 correction appends audit and ignores forged employee")
    page.goto(base + path)
    stale = save(context, page, incoming, "#collection-revise")
    check(stale.status == 409 and db("SELECT COUNT(*) FROM T_customer_collection_followup_events") == [["2"]],
          "POS-12 stale correction rejected without audit write")
    page.goto(base + path)
    invalid = save(context, page, incoming | {"revision": "2", "promise_amount": "3.001"}, "#collection-revise")
    check(invalid.status == 422 and "CORRECTED" in invalid.text(), "POS-12 invalid amount rejected without discarding entered fields")
    for key, visible in [("overdue", True), ("due", True), ("upcoming", False)]:
        show_filter(page, key)
        check(listed(page) == visible, f"POS-12 overdue filter behavior: {key}")

    page.goto(base + path)
    missing_reason = save(context, page, {"action": "close", "revision": "2"}, "#collection-close")
    check(missing_reason.status == 422, "POS-12 closure requires a reason")
    page.goto(base + path)
    close = save(context, page, {"action": "close", "revision": "2", "reason": "POS12-audit close"}, "#collection-close")
    check(close.status == 303 and db("SELECT revision,closed FROM T_customer_collection_followups") == [["3","1"]],
          "POS-12 manual close persists without deleting follow-up history")
    show_filter(page, "open")
    check(not listed(page), "POS-12 closed follow-up leaves queue even if debt remains")

    page.goto(base + path)
    new_event = {"action": "record", "revision": "3", "channel": "in_person", "outcome": "promised",
                 "note": "NEW-CONTACT", "next_on": tomorrow}
    check(save(context, page, new_event).status == 303, "POS-12 new contact after close creates another audited event")
    show_filter(page, "upcoming")
    check(listed(page), "POS-12 future appointment appears in upcoming, not due")
    show_filter(page, "due")
    check(not listed(page), "POS-12 future appointment excluded from due")
    page.goto(base + path)
    print_url = base + f"/customers/statementPrint/{customer}"
    statement = context.request.get(print_url)
    check(statement.ok and all(marker not in statement.text() for marker in ["POS12-CANARY", "CORRECTED", "NEW-CONTACT"]),
          "POS-12 printable financial statement has no follow-up notes")
    check(baseline == financial_snapshot(), "POS-12 record/correct/close paths do not change invoices, debt, dates, cash or inventory")

    admin_old_token = token_on(page, "#collection-record")
    db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='collection_followup_edit'")
    try:
        page.reload()
        check(page.locator(".collection-event-form").count() == 0 and page.locator(".collection-internal article[data-revision]").count() == 4,
              "POS-12 read-only employee sees history without write controls", (page.locator(".collection-event-form").count(), page.locator(".collection-internal article[data-revision]").count()))
        check(context.request.post(base + path, form=new_event | admin_old_token, max_redirects=0).status == 403,
              "POS-12 direct write denied without explicit grant")
    finally:
        db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('collection_followup_edit',1,'--')")

    db("DELETE FROM T_grants WHERE person_id=1 AND permission_id='reports_sales'")
    try:
        check(context.request.get(base + path).status == 403 and context.request.get(base + queue).status == 403,
              "POS-12 missing sales reports grant denies both reads despite edit grant")
    finally:
        db("INSERT INTO T_grants(permission_id,person_id,menu_group) VALUES('reports_sales',1,'office')")

    collector = run_path(str(Path(__file__).with_name("pos-phase1.py")))
    login_html = collector["request"]("login")
    collector["post"]("login", {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
                               "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}, login_html)
    receipt_form = collector["request"]("collections/collect/2")
    key = re.search(r'name="request_key" value="([^"]+)"', receipt_form)[1]
    receipt = collector["post"]("collections/collect/2", {"request_key": key, "amount": "400"}, receipt_form)
    check("400.00" in receipt and db("SELECT COUNT(*) FROM T_customer_collection_receipts") == [["3"]],
          "POS-12 existing collection route pays the remaining 400 with a real test receipt")

    show_filter(page, "open")
    check(not listed(page), "POS-12 paid customer disappears even though follow-up is still open")
    page.goto(base + path)
    check(page.locator(".collection-internal article[data-revision]").count() == 4 and "POS12-CANARY" in page.locator('article[data-revision="1"]').inner_text()
          and "POS12-audit close" in page.locator('article[data-revision="3"]').inner_text(),
          "POS-12 paid customer's full history remains readable")
    context.close()

    mobile, page = login(browser, p.devices["Pixel 7"])
    page.goto(base + path)
    expect(page.get_by_role("heading", name="سجل متابعة التحصيل", exact=False)).to_be_visible()
    check(page.locator("body").evaluate("(b) => b.scrollWidth <= innerWidth"), "POS-12 Arabic mobile history has no page overflow")
    page.emulate_media(media="print")
    expect(page.locator(".collection-internal")).to_be_hidden()
    check(True, "POS-12 direct browser print hides the internal history")
    mobile.close()
    browser.close()
