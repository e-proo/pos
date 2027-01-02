#!/usr/bin/env python3
"""Shared header acceptance on a disposable, seeded loopback installation."""
import os
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit
from uuid import uuid4
from playwright.sync_api import sync_playwright, expect

assert os.environ.get("POS_HEADER_TEST_LAB") == "disposable"
h = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base, schema, db = h["base"], h["schema"], h["db"]
assert urlsplit(base).hostname == "127.0.0.1"
assert schema.startswith("pos_") and db("SELECT DATABASE()") == [[schema]]
modern = os.environ.get("POS_MODERN_UI", "on") != "off"
output = Path(os.environ.get("POS_HEADER_OUTPUT", "/tmp/pos-header-proof"))
output.mkdir(parents=True, exist_ok=True)

def check(ok, message):
    assert ok, message
    print("PASS", message, flush=True)

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],
        args=["--no-sandbox", "--no-zygote", "--disable-dev-shm-usage", "--disable-background-networking"])
    def login(width, user, password):
        c = browser.new_context(viewport={"width": width, "height": 900}, service_workers="block")
        outside, errors = [], []
        c.route("**/*", lambda r: r.continue_() if r.request.url.startswith((base+"/", "data:", "blob:")) else (outside.append(r.request.url), r.abort()))
        p = c.new_page()
        p.on("pageerror", lambda e: errors.append(str(e)))
        p.goto(base + "/login")
        assert p.locator(".pos-app-header").count() == 0
        p.fill("#input-username", user)
        p.fill("[name=password]", password)
        p.click("#submit-button")
        p.wait_for_url("**/home")
        return c,p,outside,errors
    def visit(p, path):
        r = p.goto(base + "/" + path.lstrip("/"), wait_until="load")
        assert r and r.ok, (path,r.status if r else None)
        assert "/no_access" not in p.url and "/login" not in p.url, (path,p.url)
        return p
    def appearance(p):
        return p.locator(".pos-app-header").evaluate("""el=>{
            const style=getComputedStyle(el),brand=el.querySelector('.pos-app-brand-icon').getBoundingClientRect();
            return [Math.round(el.getBoundingClientRect().height),style.fontFamily,style.paddingInlineStart,style.paddingInlineEnd,Math.round(brand.width),Math.round(brand.height)];
        }""")
    def header(p):
        expect(p.locator(".pos-app-header")).to_have_count(1)
        assert p.locator(".topbar,.pos-nav,.navbar-default").count() == 0
        assert p.locator('link[href*="/css/pos-app-header.css?v="]').count() == 1
        box = p.locator(".pos-app-header").bounding_box()
        viewport=p.viewport_size["width"]
        assert box and box["x"] >= -1 and box["x"] + box["width"] <= viewport+1,(p.url,box,viewport)
        assert p.locator(".pos-app-user a").is_visible()
        assert p.locator("#logout_button").is_visible()
        assert p.locator(".pos-app-header").evaluate("""el=>[...el.querySelectorAll('.pos-app-brand,.pos-app-meta,.pos-app-user,.pos-app-menu,#logout_button')].every(x=>{const b=x.getBoundingClientRect();return b.left>=-1&&b.right<=innerWidth+1&&b.width>0})"""),p.url
        assert p.locator(".pos-app-header").evaluate("el=>getComputedStyle(el).backgroundColor")=="rgb(16, 61, 50)"
        menu_routes=p.locator(".pos-app-menu ul a").evaluate_all("a=>a.map(x=>new URL(x.href).pathname)")
        assert len(menu_routes)==len(set(menu_routes)), (p.url,menu_routes)
        assert p.locator(".pos-nav-group-title").count() > 0 if menu_routes else True
        quick=p.locator(".pos-app-quick")
        expected_quick=[route for route in ("/sales","/customers","/items","/receivings") if route in menu_routes]
        expect(quick).to_have_count(1 if expected_quick else 0)
        assert quick.locator("a").evaluate_all("a=>a.map(x=>new URL(x.href).pathname)")==expected_quick,(p.url,expected_quick)
        if expected_quick:
            assert quick.is_visible() and quick.get_attribute("aria-label"),p.url
            prefix=urlsplit(p.url).path.lstrip("/").split("/")[0]
            parents={'quick_receipts':'receivings','purchase-fx':'items','fx-retail':'items','supplier-payables':'suppliers','purchase-invoices':'receivings','purchase-supplier-reports':'reports','opening-balances':'customers','inventory':'items','configs':'config','collections':'customers' if '/customers' in menu_routes else 'sales'}
            expected_active="/"+parents.get(prefix,prefix)
            if urlsplit(p.url).path.lower()=="/receivings/stockcontrol" and "/items" in menu_routes: expected_active="/items"
            assert quick.locator("a[aria-current=page]").evaluate_all("a=>a.map(x=>new URL(x.href).pathname)")==([expected_active] if expected_active in expected_quick else []),p.url
            assert quick.evaluate("""el=>{
                const r=el.getBoundingClientRect();
                const contained=[...el.querySelectorAll('a')].every(x=>{
                    const b=x.getBoundingClientRect();
                    return b.left>=r.left-1&&b.right<=r.right+1&&b.top>=r.top-1&&b.bottom<=r.bottom+1&&b.width>=44&&b.height>=44&&x.scrollWidth<=x.clientWidth+1;
                });
                const separate=[...el.parentElement.querySelectorAll('.pos-app-brand,.pos-app-meta')].every(x=>{
                    const b=x.getBoundingClientRect();
                    return b.right<=r.left+1||b.left>=r.right-1||b.bottom<=r.top+1||b.top>=r.bottom-1;
                });
                return contained&&separate&&r.left>=-1&&r.right<=innerWidth+1;
            }"""),(p.url,quick.bounding_box(),viewport)
        return menu_routes
    admin=os.environ.get("POS_TEST_USERNAME","admin"); password=os.environ["POS_TEST_PASSWORD"]
    if not modern:
        c,p,_,_=login(390,admin,password)
        for path in ("home","sales","reports","items"):
            visit(p,path)
            assert p.locator(".pos-app-header").count()==0 and p.locator(".navbar-default").count()==1
        check(True,"legacy switch remains intact")
        c.close();browser.close();raise SystemExit(0)
    # Open a real synthetic shift so badge and drawer name are tested on every
    # layout. Only close the shift created here; never touch a prior shift.
    h["post"]("login",{"username":admin,"password":password},h["request"]("login"))
    drawer_name="Header proof "+uuid4().hex[:8]
    h["post"]("cash_drawers/configure",{"name":drawer_name,"sale_default":"1"},h["request"]("cash_drawers"))
    drawer=db("SELECT id FROM T_pos_cash_drawers WHERE name='"+drawer_name+"'")
    assert len(drawer)==1
    drawer_id=drawer[0][0]
    h["post"]("cash_drawers/open",{"drawer_id":drawer_id,"opening_cash":"0"},h["request"]("cash_drawers"))
    shift=db("SELECT id,version FROM T_pos_cash_shifts WHERE open_drawer_id="+drawer_id)
    assert len(shift)==1
    for width in (320,390,768,1267,1440):
        c,p,outside,errors=login(width,admin,password)
        expected=header(p)
        expected_appearance=appearance(p)
        assert len(expected)==len(set(expected)),expected
        # All actual top-level links, plus nested workspaces with their own layouts.
        paths=list(dict.fromkeys([x.lstrip("/") or "home" for x in expected] + [
            "sales","reports","items","customers","receivings","office","employees","config",
            "customers/receivables","customers/collectionQueue","items/negativeStock",
            "items/inventoryDeficitPeriods","receivings/stockControl",
            "reports/summary_sales/2026-12-01/2026-12-31/complete/all/0",
        ]))
        # Full module and nested-route inventory at desktop and phone widths;
        # the other sizes exercise the major workspace families.
        if width not in (390,1440):
            paths=["home","sales","reports","items","customers","receivings","office","employees","config","cash_drawers"]
        for path in paths:
            visit(p,path);assert header(p)==expected,(width,path,header(p),expected)
            assert appearance(p)==expected_appearance,(width,path,appearance(p),expected_appearance)
            assert p.locator(".pos-app-shift.is-open").is_visible() and drawer_name in p.locator(".pos-app-user").inner_text(),(width,path)
            module="/"+urlsplit(p.url).path.lstrip("/").split("/")[0]
            if urlsplit(p.url).path.lower()=="/receivings/stockcontrol": module="/receivings/stockControl"
            if module in expected:
                assert p.locator(".pos-app-menu a[aria-current=page]").evaluate("a=>new URL(a.href).pathname")==module,(width,path)
        check(True,f"{width}px: {len(paths)} authenticated pages share header, authorized menu and quick navigation")
        visit(p,"home")
        assert p.locator(".pos-app-quick a").count()==4
        for route in ("sales","customers","items","receivings","sales"):
            link=p.locator(f'.pos-app-quick a[href$="/{route}"]')
            expect(link).to_be_visible()
            link.focus();link.press("Enter")
            p.wait_for_url(f"**/{route}")
            assert p.locator(".pos-app-quick a[aria-current=page]").get_attribute("href").endswith("/"+route),route
        check(True,f"{width}px: direct keyboard access between all daily sections without opening the menu")
        for path in ("sales","items","reports","home","office","employees"):
            visit(p,path)
            menu=p.locator(".pos-nav-more summary")
            menu.focus();menu.press("Enter")
            expect(p.locator(".pos-nav-more")).to_have_attribute("open","")
            box=p.locator(".pos-nav-more ul").bounding_box()
            assert box and box["x"]>=-1 and box["x"]+box["width"]<=width+1,(width,path,box)
            menu.press("Escape");assert p.locator(".pos-nav-more[open]").count()==0
        check(True,f"{width}px: keyboard disclosure and menu bounds on six layouts")
        visit(p,"home");p.locator(".pos-app-user a").click()
        expect(p.locator(".modal:visible #employee_form")).to_be_visible()
        p.locator(".bootstrap-dialog-close-button button:visible").click()
        expect(p.locator(".modal:visible")).to_have_count(0)
        visit(p,"reports");p.emulate_media(media="print")
        assert not p.locator(".pos-app-header").is_visible()
        p.emulate_media(media="screen")
        if width in (390,1440):
            for path in ("sales","items","customers","receivings","employees","reports","config"):
                visit(p,path);p.screenshot(path=str(output/f"{width}-{path}.png"))
        check(not outside and not errors,f"{width}px: account modal, print boundary, no external requests or JS errors: {(outside,errors)}")
        c.close()
    # Real restricted employee, created via the normal authenticated endpoint.
    h["post"]("login",{"username":admin,"password":password},h["request"]("login"))
    for lang in ("ar-EG:arabic","en:english"):
        fields=h["fdata"](h["request"]("employees/view"),"employee_form")
        user="header_"+uuid4().hex[:9]; secret="Header-Test-1234!"
        fields.update(first_name="Header",last_name="Restricted",email="",username=user,password=secret,repeat_password=secret,language=lang,
            grant_home="home",grant_sales="sales",grant_sales_stock="sales_stock",grant_items="items",grant_receivings="receivings")
        h["json_ok"](h["post"]("employees/save",fields,h["request"]("employees/view")),"restricted header fixture")
        c,p,outside,errors=login(390,user,secret)
        expected=header(p)
        assert not p.locator(".pos-app-shift.is-open").count() and drawer_name not in p.locator(".pos-app-header").inner_text()
        assert (p.locator("html[dir=rtl]").count()==1)==lang.startswith("ar"),lang
        assert "/sales" in expected and not {"/customers","/items","/receivings","/employees","/config","/reports","/office"}.intersection(expected),expected
        visit(p,"sales");assert header(p)==expected
        # URL guard still denies a direct attempt at a restricted workspace.
        p.goto(base+"/employees");assert "/no_access" in p.url and header(p)==expected
        p.locator("#logout_button").click();p.wait_for_url("**/login")
        check(not errors and not outside,f"{lang}: restricted menu, direct denial, logout")
        c.close()
    for allow_quick in (True, False):
        fields=h["fdata"](h["request"]("employees/view"),"employee_form")
        user="header_"+uuid4().hex[:9];secret="Header-Test-1234!"
        fields.update(first_name="Alexander",last_name="Exceptionally Long Name",email="",username=user,password=secret,repeat_password=secret,language="en:english",grant_home="home")
        if allow_quick:
            fields.update(grant_sales="sales",grant_sales_stock="sales_stock",grant_customers="customers",grant_items="items",grant_items_stock="items_stock",grant_receivings="receivings",grant_receivings_stock="receivings_stock")
        h["json_ok"](h["post"]("employees/save",fields,h["request"]("employees/view")),"English shortcut fixture")
        for width in (320,390,768,1267,1440) if allow_quick else (320,1267):
            c,p,outside,errors=login(width,user,secret)
            expected=header(p)
            assert p.locator(".pos-app-quick a").count()==(4 if allow_quick else 0),(expected,width)
            if allow_quick:
                for route in ("sales","customers","items","receivings"):
                    p.locator(f'.pos-app-quick a[href$="/{route}"]').click()
                    p.wait_for_url(f"**/{route}")
                    assert header(p)==expected
                if width in (390,1267):
                    p.screenshot(path=str(output/f"quick-en-{width}.png"))
            assert not outside and not errors,(outside,errors)
            c.close()
        check(True,f"English {'all daily links' if allow_quick else 'no daily grants'}: direct links and layout")
    h["post"]("cash_drawers/close",{"shift_id":shift[0][0],"version":shift[0][1],"counted_cash":"0","counted_bank":"0","counted_check":"0","note":"Header fixture"},h["request"]("cash_drawers"))
    assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE open_drawer_id="+drawer_id)==[["0"]]
    c,p,_,_=login(1440,admin,password)
    assert p.locator(".pos-app-shift").is_visible() and p.locator(".pos-app-shift.is-open").count()==0
    c.close()
    check(True,"authenticated header accurately reflects open/closed synthetic shift state")
    browser.close()
