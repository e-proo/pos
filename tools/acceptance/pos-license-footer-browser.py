#!/usr/bin/env python3
"""Verify epro POS product attribution and genuine error-page behavior in a seeded local instance."""
import os
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")


def verify_no_upstream_attribution(page):
    expect(page.locator('a[href="https://opensourcepos.org"]')).to_have_count(0)
    expect(page.locator('a[href^="https://github.com/opensourcepos/opensourcepos/commit/"]')).to_have_count(0)
    expect(page.locator('a[href^="https://github.com/opensourcepos/opensourcepos/issues/"]')).to_have_count(0)
    expect(page.locator("#footer")).to_have_count(0)
    expect(page.locator("body")).not_to_contain_text("Open Source Point of Sale")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking", "--no-proxy-server"],
    )
    sessions = []
    errors_by_width = []
    for width in (320, 390, 1280):
        context = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        assert page.goto(f"{base}/login").ok
        verify_no_upstream_attribution(page)
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))
        for path in ("home", "items", "customers", "sales", "reports", "config"):
            response = page.goto(f"{base}/{path}")
            assert response and response.ok, (path, response)
            verify_no_upstream_attribution(page)

        page.locator('a[href="#system_tab"]').click()
        page.locator('a[href="#license_tabs"]').click()
        expect(page.locator("#license_tabs")).to_be_visible()
        expect(page.locator("#license_0")).to_be_visible()
        assert page.locator("#license_0").input_value().startswith("epro POS\nSoftware distribution notice")
        expect(page.locator("#license_tabs")).to_contain_text("Composer Libraries")
        expect(page.locator("#license_tabs")).to_contain_text("NPM Production Libraries")
        print(f"PASS {width}px login, six modules, epro notice and independent dependency sections", flush=True)

        sessions.append((width, context.storage_state()))
        context.close()

    for width, state in sessions:
        context = browser.new_context(
            viewport={"width": width, "height": 900}, service_workers="block", storage_state=state
        )
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()
        errors = []
        for missing in ("pos-license-missing-page", "poslicense404probe/missing"):
            response = page.goto(f"{base}/{missing}", wait_until="domcontentloaded")
            code = response.status if response else None
            print(
                f"ERROR-PAGE probe width={width} path=/{missing} status={code} "
                f"final_path={urlsplit(page.url).path} title={page.title()!r}",
                flush=True,
            )
            if code != 404:
                errors.append((missing, code, urlsplit(page.url).path))
                continue
            verify_no_upstream_attribution(page)
            expect(page.locator("main .code")).to_have_text("404")
        context.close()
        if errors:
            errors_by_width.extend((width, *error) for error in errors)
        else:
            print(f"PASS {width}px two genuine rendered HTTP 404 pages without upstream attribution", flush=True)
    browser.close()
    assert not errors_by_width, f"Unrouted URL did not return a rendered HTTP 404: {errors_by_width}"
