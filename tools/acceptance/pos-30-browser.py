#!/usr/bin/env python3
"""Signed-in responsive acceptance; run after pos-24.py on its synthetic DB."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

base = os.environ["POS_URL"].rstrip("/")
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("127.0.0.1", "localhost")
assert "acceptance" in os.environ["POS_ACCEPTANCE_DATABASE"]
expected_modern = os.environ.get("POS_MODERN_UI", "on") != "off"
username = os.environ.get("POS_TEST_USERNAME", "admin")
password = os.environ.get("POS_TEST_PASSWORD", "pointofsale")
barcode = "2000000000046"  # synthetic POS-24 fixture only
name = "TEST-P24-MILK"

def check(result, label):
    assert result, label
    print("PASS " + label, flush=True)

def page_at(browser, width, user=username):
    context = browser.new_context(viewport={"width":width,"height":850},
                                  is_mobile=width < 768, has_touch=width < 768, service_workers="block")
    context.route("**/*", lambda event: event.continue_() if event.request.url.startswith(base + "/") else event.abort())
    page = context.new_page()
    page.goto(base + "/login")
    page.locator("#input-username").fill(user)
    page.locator("input[name=password]").fill(password)
    page.locator("#submit-button").click()
    page.locator(".wrapper").wait_for()
    return context,page

def route(page, path, selector=".pos-content", check_width=True):
    response=page.goto(base + "/" + path, wait_until="load")
    if not response or not response.ok:
        raise AssertionError(f"{path}: {None if not response else response.status} {(page.title())}")
    assert page.locator(selector).count(), (path, selector)
    if check_width:
        width=page.evaluate("({scroll:document.documentElement.scrollWidth, viewport:document.documentElement.clientWidth})")
        if width["scroll"]>width["viewport"]+1:
            culprits=page.evaluate("""() => Array.from(document.querySelectorAll('body *')).filter(x=>{
              const b=x.getBoundingClientRect();return b.width>0 && b.left < -2 && !x.closest('.table-responsive,.pos-scroll,.fixed-table-body');
            }).slice(0,8).map(x=>x.tagName+'.'+x.className)""")
            raise AssertionError((path,width,culprits))
    return response

with sync_playwright() as playwright:
    browser=playwright.chromium.launch(executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"))
    if not expected_modern:
        c,p=page_at(browser,390)
        route(p,"sales","#register_wrapper",False)
        check(p.locator("body.pos-modern").count()==0 and p.locator(".navbar-default").count()>0
              and not p.locator(".pos-sale-quick-actions").is_visible(),"legacy release switch retains register and navigation")
        c.close()
    else:
        for width in (320,390,768,1280):
            c,p=page_at(browser,width)
            errors=[]
            p.on("pageerror",lambda e: errors.append((p.url, str(e))))
            response=route(p,"home",".pos-home-grid")
            check(p.locator("html[dir=rtl]").count()==1 and p.locator(".pos-module-card").count()>0,
                  f"{width}px RTL authenticated home")
            menu=p.locator(".pos-nav-more summary")
            menu.focus()
            menu.press("Enter")
            check(p.locator(".pos-nav-more[open]").count()==1,f"{width}px all modules keyboard disclosure")
            menu.press("Escape")
            check(p.locator(".pos-nav-more[open]").count()==0,f"{width}px keyboard dismissal")
            for path in ("office", "sales", "customers", "customers/receivables", "customers/collectionQueue", "items",
                         "items/negativeStock", "items/inventoryDeficitPeriods", "receivings",
                         "quick_receipts", "receivings/stockControl", "inventorycosting", "reports",
                         "suppliers","expenses","employees","cashups","config"):
                route(p,path)
            check(not errors,f"{width}px authenticated module matrix without page errors: {errors}")
            route(p,"sales")
            check(p.locator(".pos-sale-intro").is_visible() and not p.locator(".pos-sale-quick-actions").is_visible(),f"{width}px correct register controls")
            c.close()

        c,p=page_at(browser,390)
        route(p,"sales")
        p.locator("#item").fill(barcode)
        with p.expect_response(lambda r:r.request.method=="POST" and "/sales/add" in r.url):
            p.locator("#item").press("Enter")
        p.locator(".pos-sale-line").first.wait_for()
        check(name in p.locator(".pos-sale-line").first.inner_text(),"barcode adds actual item to mobile cart")
        check(p.locator(".pos-sale-quick-amount").inner_text().strip()!="","mobile total stays visible with cart")
        p.locator("#pos-sale-item-shortcut").click()
        check(p.locator("#item").evaluate("(field)=>document.activeElement===field"),"mobile item shortcut focuses scan field")
        p.locator("#pos-sale-payment-shortcut").click()
        check(p.locator("#payment_details").evaluate("(el)=>el===document.activeElement"),"payment shortcut moves focus to actual controls")
        p.locator("#amount_tendered:enabled").fill("200")
        with p.expect_response(lambda r:r.request.method=="POST" and "/sales/addPayment" in r.url):
            p.locator("#add_payment_button").click()
        p.locator("#finish_sale_button").wait_for()
        with p.expect_response(lambda r:r.request.method=="POST" and "/sales/complete" in r.url):
            p.locator("#finish_sale_button").click()
        p.locator(".pos-receipt-document").wait_for()
        check(name in p.locator("body").inner_text(),"cash sale finishes through mobile UI and renders actual receipt")
        c.close()

        c,p=page_at(browser,390,"pos24restricted")
        route(p,"home")
        navigation = p.locator(".pos-nav-more a").evaluate_all("(links) => links.map(link => link.pathname)")
        cards = p.locator(".pos-home-grid a").evaluate_all("(links) => links.map(link => link.pathname)")
        ids = {path.rstrip("/").rsplit("/",1)[-1] for path in navigation}
        check(set(navigation)==set(cards) and not ids.intersection({"config","customers","employees"}),
              f"restricted cashier navigation matches authorized home modules: {sorted(ids)}")
        quick=p.locator(".pos-nav-quick a").evaluate_all("(links) => links.map(link => link.pathname.split('/').filter(Boolean).pop())")
        check("sales" in quick and "customers" not in quick, "cashier can quickly open sales without exposing customer tools")
        route(p,"sales",".pos-sale-workspace")
        denial=p.goto(base+"/customers/receivables?format=json")
        check(denial.status in (403,404) or "/no_access/" in urlsplit(p.url).path,
              "restricted cashier cannot read receivables")
        c.close()
    browser.close()
