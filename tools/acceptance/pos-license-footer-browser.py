#!/usr/bin/env python3
"""Verify original upstream attribution on real seeded local POS pages without external traffic."""
import os
import json
import re
from datetime import date
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")


def verify_visible(footer):
    expect(footer).to_be_visible()
    footer.scroll_into_view_if_needed()
    expect(footer).to_be_in_viewport()
    link = footer.locator('a[href="https://opensourcepos.org"]')
    expect(link).to_be_visible()
    expect(link).to_be_in_viewport()
    assert footer.evaluate("el => getComputedStyle(el).opacity") == "1"


with sync_playwright() as p:
    expected_release = os.environ.get('POS_EXPECT_RELEASE_IDENTITY_JSON')
    expected_release = json.loads(expected_release) if expected_release else None
    browser = p.chromium.launch(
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
        login_footer = page.locator("footer")
        verify_visible(login_footer)
        expect(login_footer).to_contain_text("Open Source Point of Sale")
        page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
        page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
        page.locator("#submit-button").click()
        page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"))
        for path in ("home", "items", "customers", "sales", "reports"):
            response = page.goto(f"{base}/{path}")
            assert response and response.ok, (path, response)
            footer = page.locator("#footer")
            expect(footer).to_have_count(1)
            verify_visible(footer)
            expect(footer).to_have_css("direction", "ltr")
            expect(footer).to_contain_text(re.compile(r"© 2010 - " + str(date.today().year) + r"\s*·\s*opensourcepos\.org\s*·\s*\S+\s*-\s*\S+"))
            commit_link = footer.locator('a[href^="https://github.com/opensourcepos/opensourcepos/commit/"]')
            expect(commit_link).to_be_visible()
            if expected_release:
                expect(commit_link).to_have_attribute('href', 'https://github.com/opensourcepos/opensourcepos/commit/' + expected_release['commit'].lower())
                expect(commit_link).to_have_text(expected_release['commit'][:6].lower())
                expect(footer).to_contain_text(expected_release['version'])
        print(f"PASS {width}px login and five full module license footers", flush=True)
        sessions.append((width, context.storage_state()))
        context.close()

    for width, state in sessions:
        context = browser.new_context(
            viewport={"width": width, "height": 900}, service_workers="block", storage_state=state
        )
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
        page = context.new_page()

        # Explicitly report the HTTP result instead of losing the real failure
        # behind a bare assertion. Probe both a flat and a nested unrouted URL;
        # these must be rendered app error pages, not empty API responses.
        errors = []
        for missing in ("pos-license-missing-page", "poslicense404probe/missing"):
            response = page.goto(f"{base}/{missing}", wait_until="domcontentloaded")
            footer = page.locator("footer")
            code = response.status if response else None
            # Do not emit arbitrary response bodies or exception stack traces.
            print(
                f"ERROR-PAGE probe width={width} path=/{missing} status={code} "
                f"final_path={urlsplit(page.url).path} title={page.title()!r} footer_count={footer.count()}",
                flush=True,
            )
            if code != 404:
                errors.append((missing, code, urlsplit(page.url).path))
                continue
            verify_visible(footer)
            expect(footer).to_contain_text("Open Source Point of Sale")
            expect(page.locator("main .code")).to_have_text("404")
        context.close()
        if errors:
            errors_by_width.extend((width, *error) for error in errors)
        else:
            print(f"PASS {width}px two genuine rendered HTTP 404 license footers", flush=True)
    browser.close()
    assert not errors_by_width, f"Unrouted URL did not return a rendered HTTP 404: {errors_by_width}"
