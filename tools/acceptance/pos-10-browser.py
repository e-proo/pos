#!/usr/bin/env python3
"""Open the Arabic customers and receivables UI after the disposable POS-10 fixture."""
import os
from runpy import run_path
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

v = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db = v["base"], v["schema"], v["db"]
assert v["urlsplit"](base).hostname in {"127.0.0.1", "localhost"}
assert v["re"].fullmatch(r"(?:pos|ospos)[a-z0-9_]*(?:acceptance|test)[a-z0-9_]*", schema)
assert db("SELECT DATABASE()") == [[schema]]
assert db("SELECT COUNT(*) FROM T_sales") == [["13"]]

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"), args=[
        "--no-zygote", "--disable-dev-shm-usage", "--disable-breakpad", "--disable-crash-reporter",
        "--disable-background-networking", "--no-proxy-server",
        "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1",
    ])
    for profile in (
        {"viewport": {"width": 1366, "height": 900}},
        p.devices["Pixel 7"],
    ):
        context = browser.new_context(**profile, service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        page.goto(base + "/login")
        page.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME", "admin"))
        page.locator("input[name=password]").fill(os.environ.get("POS_TEST_PASSWORD", "pointofsale"))
        with page.expect_response(lambda response: response.url == base + "/login" and response.request.method == "POST"):
            page.locator("button[type=submit],input[type=submit]").first.click()
        page.goto(base + "/customers")
        page.get_by_role("link", name="المدينون والمتأخرات").click()
        expect(page.get_by_role("heading", name="المدينون والمتأخرات")).to_be_visible()
        page.locator("#debt-filter").select_option("overdue")
        page.locator("#debt-search").fill("777000010")
        page.get_by_role("button", name="عرض", exact=True).click()
        expect(page.locator("#receivables-table tbody tr")).to_have_count(1)
        page.locator("#receivables-table tbody a").click()
        expect(page.get_by_role("heading", name="كشف حساب العميل", exact=False)).to_be_visible()
        expect(page.get_by_role("columnheader", name="تاريخ الاستحقاق")).to_be_visible()
        print(f"PASS Chromium {page.viewport_size}: customers → search/filter → statement with due dates", flush=True)
        context.close()
    browser.close()
