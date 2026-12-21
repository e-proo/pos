#!/usr/bin/env python3
"""Keyboard and narrow-layout smoke check; never opens a non-loopback URL."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
from runpy import run_path
import os,re

fixture=run_path(str(Path(__file__).with_name('pos-phase1.py')))
base=fixture["base"]
assert fixture["urlsplit"](base).scheme=="http" and fixture["urlsplit"](base).hostname in {"localhost","127.0.0.1"}
assert re.fullmatch(r'pos40_workspace_[0-9]+_test',fixture["schema"])
assert fixture["db"]("SELECT DATABASE()")==[[fixture["schema"]]]
failures=[]
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],args=["--no-zygote","--disable-dev-shm-usage"])
    for width in (390,640,1280):
        pg=browser.new_page(viewport=dict(width=width,height=850),service_workers="block")
        pg.route("**/*",lambda route:route.continue_() if route.request.url.startswith(base+"/") else route.abort())
        pg.goto(base+"/login")
        pg.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME","admin"))
        pg.locator('input[name=password]').fill(os.environ.get("POS_TEST_PASSWORD","pointofsale"))
        pg.locator("#submit-button").click()
        pg.wait_for_url(lambda url:not url.endswith("/login"))
        for mod,form in (("customers","customer_form"),("suppliers","supplier_form")):
            assert pg.goto(base+"/"+mod).ok
            button=pg.locator(f'button[data-href="{mod}/view"]')
            expect(button).to_be_visible()
            for _ in range(65):
                pg.keyboard.press("Tab")
                if button.evaluate("x => document.activeElement === x"):
                    break
            else:
                raise AssertionError(f"{mod}: Add button not reachable by Tab at {width}")
            pg.keyboard.press("Enter")
            name=pg.locator(f"#{form} input[name=first_name]")
            expect(name).to_be_visible()
            expect(name).to_be_editable()
            if mod == "customers":
                name.fill("عميل اختبار")
                form_el = pg.locator(f"#{form}")
                form_el.locator('input[name="last_name"]').fill("QADate")
                # The date picker normally supplies this readonly field. This
                # fixture simulates an invalid displayed value without a write.
                date = form_el.locator('input[name="date"]')
                date.evaluate("(el) => { el.value = '2026-02-30 09:00:00'; }")
                save = pg.locator(".modal:visible #submit")
                consent = form_el.locator('input[name="consent"]')
                if consent.is_visible():
                    consent.check()
                with pg.expect_response(lambda resp: resp.request.method == "POST" and "/customers/save" in resp.url,
                                        timeout=7500) as saved:
                    save.click()
                assert saved.value.json().get("field") == "date"
                alert = pg.locator(".modal:visible .customer-save-error")
                expect(alert).to_be_visible()
                expect(alert).to_contain_text(re.compile(r"تاريخ|(?:valid|correct) date", re.I))
                expect(name).to_have_value("عميل اختبار")
                expect(form_el.locator('input[name="last_name"]')).to_have_value("QADate")
                expect(save).to_be_enabled()
                print(f"PASS customer invalid date retains modal, fields, and retry button at {width}px",flush=True)
            name.focus()
            pg.keyboard.press("Escape")
            try:
                expect(name).not_to_be_visible(timeout=850)
            except AssertionError:
                failures.append((mod,width))
                print(f"FAIL {mod} {width}px: Escape did not close the focused dialog",flush=True)
                pg.locator(".modal:visible .bootstrap-dialog-close-button button").click()
                expect(name).not_to_be_visible()
            assert pg.evaluate("document.documentElement.scrollWidth - innerWidth")<=2
            print(f"PASS {mod} new form via Tab/Enter; page fits {width}px",flush=True)
        pg.close()
    browser.close()

raise SystemExit(bool(failures))
