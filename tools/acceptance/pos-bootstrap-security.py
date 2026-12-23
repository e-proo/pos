#!/usr/bin/env python3
"""Verify backported Bootstrap security and compatibility on built runtime assets."""
import os
import re
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

BASE = os.environ["POS_URL"].rstrip("/")
assert __debug__ and urlsplit(BASE).hostname in ("127.0.0.1", "localhost")
assert os.environ.get("POS_ACCEPTANCE_DATABASE") == "ospos_demo"
MARK = "POS Bootstrap 3.4.1 security backports"

def check(condition, label):
    if not condition:
        raise AssertionError(label)
    print("PASS", label, flush=True)

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
        args=["--no-zygote", "--disable-dev-shm-usage", "--no-proxy-server"])
    for width in (320, 1280):
        for debug in (False, True):
            context = browser.new_context(viewport={"width":width,"height":900},
                has_touch=width<768, is_mobile=width<768, service_workers="block")
            context.route("**/*", lambda r: r.continue_() if r.request.url.startswith((BASE + "/", "data:", "blob:")) else r.abort())
            page = context.new_page()
            page.set_default_timeout(15000)
            page.goto(BASE + "/login")
            page.fill("#input-username", os.environ["POS_TEST_USERNAME"])
            page.fill("[name=password]", os.environ["POS_TEST_PASSWORD"])
            page.click("#submit-button")
            page.wait_for_url(lambda url: not url.endswith("/login"))
            response = page.goto(BASE + "/items" + ("?debug=true" if debug else ""))
            assert response.ok
            page.wait_for_function("() => Boolean(window.jQuery && jQuery.fn.button && jQuery.fn.tooltip && jQuery.fn.popover && jQuery.fn.modal)")
            mode = f'{width}px {"debug" if debug else "production"}'
            sources = page.locator("script[src]").evaluate_all("(els) => els.map(el => el.src)")
            pattern = r"/resources/js/bootstrap-[0-9a-f]+\.js$" if debug else r"/resources/opensourcepos-[0-9a-f]+\.min\.js$"
            assets = [url for url in sources if re.search(pattern, url)]
            check(len(assets) == 1, mode + " loads the expected Bootstrap asset")
            script = context.request.get(assets[0])
            check(script.ok and MARK in script.text(), mode + " served asset contains the security backports")
            check(page.evaluate("jQuery.fn.button.Constructor.VERSION") == "3.4.1", mode + " legacy API compatibility")
            result = page.evaluate("""async () => {
                const $ = window.jQuery;
                const fixture = $('<div>').appendTo('body');
                const wait = () => new Promise(resolve => setTimeout(resolve, 35));
                const label = '<em data-pos-canary="button">literal</em> & 42';
                const icon = $('<span>').addClass('glyphicon glyphicon-ok').text('icon');
                const button = $('<button type="button">').append(icon).append(document.createTextNode(' حفظ')).appendTo(fixture);
                button.attr('data-loading-text', label);
                const original = button.html();
                button.button('loading'); await wait();
                const buttonSafe = button.text() === label && button.find('[data-pos-canary]').length === 0 && button.prop('disabled');
                button.button('reset'); await wait();
                const restore = button.html() === original && !button.prop('disabled');
                const input = $('<input type="button">').val('original').attr('data-loading-text', label).appendTo(fixture);
                input.button('loading'); await wait();
                const inputSafe = input.val() === label && input.prop('disabled');
                input.button('reset'); await wait();
                const inputRestore = input.val() === 'original' && !input.prop('disabled');
                const numeric = $('<button type="button">').attr('data-loading-text', '42').text('original').appendTo(fixture);
                numeric.button('loading'); await wait();
                const numericSafe = numeric.text() === '42';
                const resetLabel = $('<button type="button">').attr('data-reset-text', label).text('original').appendTo(fixture);
                resetLabel.button('reset'); await wait();
                const resetSafe = resetLabel.text() === label && !resetLabel.find('[data-pos-canary]').length;

                // Simulate a named DOM property shadow without executing an injected payload.
                const descriptor = Object.getOwnPropertyDescriptor(document, 'implementation');
                const shadow = document.createElement('form');
                shadow.name = 'implementation';
                fixture[0].appendChild(shadow);
                let tip, pop;
                try {
                    Object.defineProperty(document, 'implementation', { value: shadow, configurable: true });
                    const safeFragment = '<b>عربي</b><span onmouseover="void 0">content</span><form data-pos-canary="html">discard</form>';
                    tip = $('<button type="button">').text('tooltip').appendTo(fixture);
                    tip.tooltip({title: safeFragment, html: true, animation: false, trigger: 'manual', container: fixture[0]});
                    tip.tooltip('show');
                    const tipNode = tip.data('bs.tooltip').tip();
                    const tooltipSafe = tipNode.find('.tooltip-inner b').text() === 'عربي'
                        && tipNode.find('form, [onmouseover]').length === 0;
                    pop = $('<button type="button">').text('popover').appendTo(fixture);
                    pop.popover({title:'title', content: safeFragment, html:true, animation:false, trigger:'manual', container:fixture[0]});
                    pop.popover('show');
                    const popNode = pop.data('bs.popover').tip();
                    const popoverSafe = popNode.find('.popover-content b').text() === 'عربي'
                        && popNode.find('form,[onmouseover]').length === 0;
                    const nativeParser = window.DOMParser;
                    let sanitizerFailsClosed = false;
                    try {
                        window.DOMParser = function () { throw new Error('test parser unavailable'); };
                        const fallback = $('<button type="button">').appendTo(fixture);
                        fallback.tooltip({title: 'test', trigger: 'manual'});
                        sanitizerFailsClosed = fallback.data('bs.tooltip').options.template === '';
                    } finally {
                        window.DOMParser = nativeParser;
                    }
                    return {buttonSafe, restore, inputSafe, inputRestore, numericSafe, resetSafe, tooltipSafe, popoverSafe, sanitizerFailsClosed};
                } finally {
                    if (descriptor) Object.defineProperty(document, 'implementation', descriptor);
                    else delete document.implementation;
                    if (tip) tip.tooltip('destroy');
                    if (pop) pop.popover('destroy');
                    fixture.remove();
                }
            }""")
            for name, passed in result.items():
                check(passed, mode + " " + name)
            expect(page.locator('#table')).to_be_visible()
            page.locator('[data-href="items/view"]').first.click()
            modal = page.locator(".modal:visible")
            expect(modal.locator('[name=name]').first).to_be_visible()
            # Wait for the real BootstrapDialog to finish opening. On touch-sized
            # screens the user taps the close control; on desktop exercise Escape.
            expect(modal.locator('button.close')).to_be_visible()
            if width < 768:
                modal.locator('button.close').click()
            else:
                modal.locator('[name=name]').first.focus()
                page.keyboard.press("Escape")
            expect(modal).to_have_count(0)
            check(True, mode + " actual item modal opens and dismisses")
            check(page.evaluate("document.documentElement.scrollWidth <= innerWidth+2"), mode + " no page overflow")
            context.close()
    browser.close()
