#!/usr/bin/env python3
"""Compare Arabic layout and form behavior in headless browser and narrow reflow."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect, TimeoutError
from runpy import run_path
from urllib.parse import urlsplit,parse_qs
import os, re

if not __debug__:
    raise SystemExit("refusing to run fixture checks with Python assertions disabled")

fx = run_path(str(Path(__file__).with_name("pos-phase1.py")))
base = fx["base"]
assert fx["urlsplit"](base).scheme == "http" and fx["urlsplit"](base).hostname in ("localhost","127.0.0.1")
assert re.fullmatch(r"pos40_workspace_[0-9]+_test", fx["schema"])
assert fx["db"]("SELECT DATABASE()") == [[fx["schema"]]]
cid = int(fx["db"]("SELECT person_id FROM T_people WHERE UPPER(first_name)='TEST-P1'")[0][0])
paths = ("customers", f"customers/profile/{cid}", f"customers/activity/{cid}", "suppliers","cashups","receivings")
failures=[]

def result(ok,label,detail=""):
    print(f"{'PASS' if ok else 'FAIL'} {label}{': '+str(detail) if detail else ''}",flush=True)
    if not ok: failures.append(label)

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"],args=["--no-zygote","--disable-dev-shm-usage"])
    cases = [(f"{w}px", dict(viewport=dict(width=w,height=850))) for w in (320,390,768,992,1280)]
    cases += [("Android simulated", {k:v for k,v in p.devices["Pixel 7"].items() if k!="default_browser_type"}),
              ("200% reflow proxy (1280px -> 640 CSS px)",dict(viewport=dict(width=640,height=450),device_scale_factor=2))]
    for label,options in cases:
        ctx = browser.new_context(**options, service_workers="block")
        pg = ctx.new_page()
        pg.route("**/*",lambda r:r.continue_() if r.request.url.startswith(base+"/") else r.abort())
        pg.goto(base+"/login")
        pg.locator("#input-username").fill(os.environ.get("POS_TEST_USERNAME","admin"))
        pg.locator('input[name=password]').fill(os.environ.get("POS_TEST_PASSWORD","pointofsale"))
        pg.locator("#submit-button").click()
        pg.wait_for_url(lambda url:not url.endswith("/login"))
        for path in paths:
            response = pg.goto(base+"/"+path)
            width, overflow, rtl = pg.evaluate("[innerWidth,document.documentElement.scrollWidth-innerWidth,getComputedStyle(document.documentElement).direction]")
            expected = "cash_drawers" if path == "cashups" else path
            if path == f"customers/activity/{cid}":
                expected=f"customers/statementPrint/{cid}"
                query=parse_qs(urlsplit(pg.url).query)
                correct_view=query.get('tab')==['purchases'] and query.get('view')==['documents']
            else:
                correct_view=True
            result(response.ok and urlsplit(pg.url).path.rstrip('/') == '/'+expected and correct_view and overflow<=2 and rtl=="rtl",
                   label+" "+path,(response.status,width,overflow,rtl))
        for mod in ("customers","suppliers"):
            pg.goto(base+"/"+mod)
            try:
                pg.locator(f'button[data-href="{mod}/view"]').click(timeout=5000)
                modal = pg.locator(".modal:visible")
                name = modal.locator('input[name=first_name]')
                save = modal.locator("#submit")
                expect(name).to_be_visible(timeout=5000)
                name.fill("فحص قبول")
                expect(name).to_have_value("فحص قبول")
                save.scroll_into_view_if_needed()
                expect(save).to_be_visible()
                assert save.evaluate("el=>{const r=el.getBoundingClientRect();return r.x>=0 && r.right<=innerWidth && r.top>=0 && r.bottom<=innerHeight;}")
                pg.keyboard.press("Escape")
                expect(modal).not_to_be_visible()
                result(True,label+" "+mod+" form editable, save visible, Escape dismisses")
            except (AssertionError,TimeoutError) as e:
                result(False,label+" "+mod+" form",str(e).splitlines()[0])
        ctx.close()
    browser.close()
raise SystemExit(bool(failures))
