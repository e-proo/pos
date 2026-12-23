#!/usr/bin/env python3
"""Read-only UI smoke of an explicitly seeded disposable loopback database."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright,expect
base=os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).hostname=="127.0.0.1" and os.environ["POS_ACCEPTANCE_DATABASE"]=="ospos_demo"
sections={"receivings":"register", "quick_receipts":"quick", "receivings/stockControl":"controls","purchase-fx":"rates","fx-retail":"pricing","supplier-payables":"payables","purchase-supplier-reports":"reports"}
routes=["home","items","item_kits","customers","suppliers","employees","expenses","cash_drawers","office","reports","sales","opening-balances"]
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],args=["--no-zygote","--disable-dev-shm-usage","--no-proxy-server"])
    for width in (320,390,1280):
        ctx=browser.new_context(viewport={"width":width,"height":850},has_touch=width<768,is_mobile=width<768,service_workers="block")
        ctx.route("**/*",lambda r:r.continue_() if r.request.url.startswith((base+"/","data:","blob:")) else r.abort())
        page=ctx.new_page();page.set_default_timeout(12000)
        page.goto(base+"/login");page.fill("#input-username",os.environ["POS_TEST_USERNAME"]);page.fill("[name=password]",os.environ["POS_TEST_PASSWORD"]);page.click("#submit-button");page.wait_for_url(lambda x:not x.endswith("/login"))
        def verify(path):
            assert urlsplit(page.url).path.rstrip("/") in ("/"+path,"") if path=="home" else urlsplit(page.url).path.rstrip("/")=="/"+path
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+2"),(width,path)
            assert page.locator("html").get_attribute("dir")=="rtl"
            print("PASS",width,path,flush=True)
        for path in routes:
            r=page.goto(base+"/"+path);assert r.ok,(path,r.status);verify(path)
        page.goto(base+"/receivings");verify("receivings")
        for path,key in list(sections.items())[1:]:
            target=page.locator(f'.recv-section-nav [data-receiving-section="{key}"]')
            if not target.is_visible(): page.locator(".recv-section-nav .pw-switch").first.click()
            expect(target).to_be_visible();target.click();page.wait_for_url(base+"/"+path);verify(path)
        page.goto(base+"/fx-retail?tab=sources")
        page.locator("#fx-add-source").click();expect(page.locator("#fx-cost-source")).to_be_visible()
        page.keyboard.press("Escape");expect(page.locator("#fx-cost-source")).to_be_hidden()
        print("PASS",width,"FX source dialog opens and closes",flush=True)
        ctx.close()
    browser.close()
