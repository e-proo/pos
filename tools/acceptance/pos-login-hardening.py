#!/usr/bin/env python3
"""Real localhost authentication acceptance; requires a fresh disposable DB.

Run with throttle.capacity=5, throttle.ipCapacity=30, throttle.seconds=10.
Do not run against a live shop. Session rows are deliberately adjusted only in
this isolated fixture to exercise expiration and invalidation.
"""
import concurrent.futures
import http.cookiejar
import importlib.util
import json
import re
import time
from html import unescape
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, Request

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert __debug__ and urlsplit(h.base).hostname in ("127.0.0.1","localhost")
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees") == [["1"]]

def browser():
    jar = http.cookiejar.CookieJar()
    opener = build_opener(HTTPCookieProcessor(jar), h.LocalRedirect())
    with opener.open(h.base + "/login",timeout=20) as res:
        page = res.read().decode()
    fields = dict(re.findall(r'name=["\']([^"\']*csrf[^"\']*)["\'][^>]*value=["\']([^"\']+)["\']',page,re.I))
    assert fields
    return opener,jar,fields

def post(client, path, data, ajax=True, headers=None):
    http,jar,csrf=client
    hdr={"Content-Type":"application/x-www-form-urlencoded", **(headers or {})}
    if ajax: hdr["X-Requested-With"]="XMLHttpRequest"
    req=Request(h.base+"/"+path,data=urlencode({**data,**csrf},doseq=True).encode(),headers=hdr)
    try:
        with http.open(req,timeout=30) as res:
            return res.status, res.read().decode(), res.headers, res.geturl()
    except HTTPError as exc:
        return exc.code, exc.read().decode(), exc.headers, exc.geturl()

def attempt(client,user,password,**kwargs):
    return post(client,"login",{"username":user,"password":password},**kwargs)

def login(user,password):
    client=browser()
    initial=next(c.value for c in client[1] if c.name=="ospos_session")
    status,body,headers,url=attempt(client,user,password)
    h.check(status==200 and "login-form" not in body and url.rstrip("/").endswith("/home"),"valid login "+user)
    updated=next(c.value for c in client[1] if c.name=="ospos_session")
    h.check(updated!=initial,"session id regenerated "+user)
    return client

password="FixturePass123!"
admin=login("admin","pointofsale")
h.http,h.cookie,h.csrf_token=admin

def employee(username,extra=()):
    fields={"first_name":"Fixture","last_name":"Staff","username":username,"password":password,
            "phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"",
            "comments":"","language":"en:english","email":"","grant_home":"home"}
    for grant in extra:
        fields["grant_"+grant]=grant
        fields["menu_group_"+grant]="home"
    result=h.json_ok(h.post("employees/save",fields,h.request("employees")),"created "+username)
    return int(result["id"])

long_name = "long_password_fixture"
long_result = json.loads(h.post("employees/save",{"first_name":"Fixture","last_name":"Long","username":long_name,
    "password":"a"*73,"language":"en:english","email":"","grant_home":"home"},h.request("employees")))
h.check(not long_result["success"] and h.db(f"SELECT COUNT(*) FROM T_employees WHERE username='{long_name}'")==[["0"]],
        "oversized password rejected instead of silently truncated")
staff=employee("loginstaff",["sales","sales_stock"])
alias=employee("cafe")
other=employee("othercashier")
parallel_employee=employee("paralleluser")
reset=employee("resetuser")
h.check(h.db("SELECT COUNT(*) FROM T_employees WHERE username='CAFE'") == [["1"]],"fixture account collation resolves case alias")
accent_alias = "café" if h.db("SELECT COUNT(*) FROM T_employees WHERE username='café'")==[["1"]] else "cAfE"

# Migration authorization: credentials of an ordinary employee do not confer
# administrative powers or leave an authenticated session behind.
client=browser()
before=h.db("SELECT COUNT(*) FROM T_migrations")
status,body,_,_=post(client,"migrate",{"username":"loginstaff","password":password})
h.check(status==403 and not json.loads(body)["success"],"non-admin correct credentials cannot run migration")
h.check(h.db("SELECT COUNT(*) FROM T_migrations")==before,"migration history unchanged")
with client[0].open(h.base+"/home",timeout=20) as res:
    h.check("login-form" in res.read().decode(),"denied migration creates no logged-in identity")

# All aliases of the same real account, including across anonymous sessions,
# share the same attempt limit.
for username in ("cafe","CAFE","CaFe","cafe ",accent_alias):
    status,body,_,_=attempt(browser(),username,"WrongPass123!")
    h.check(status==200 and "login-form" in body,"same account failed attempt")
locked=browser()
status,body,headers,_=attempt(locked,"CAFE",password,headers={"X-Forwarded-For":"203.0.113.55"})
h.check(status==429 and json.loads(body)["retry_after"]>0,"sixth attempt blocked even with valid password and spoofed proxy header")
wait=int(headers["Retry-After"])
h.check(0<wait<=10,"Retry-After bounded by configured window")
status,body,html_headers,_=attempt(locked,"cafe",password,ajax=False)
h.check(status==429 and "<html" in body and ("seconds" in body or "ثانية" in body) and "/login" in unescape(body),"normal login receives usable HTML cooldown page",(status,html_headers.get("Content-Type"),body[:180]))
h.check(int(html_headers["Retry-After"])<=wait,"denied requests do not extend lock")
login("othercashier",password)
time.sleep(wait+1)
login("cafe",password)

# Concurrent PHP workers must admit exactly five credential checks.
clients=[browser() for _ in range(10)]
with concurrent.futures.ThreadPoolExecutor(max_workers=10) as pool:
    statuses=list(pool.map(lambda c: attempt(c,"paralleluser","WrongPass123!")[0],clients))
h.check(statuses.count(200)==5 and statuses.count(429)==5,"atomic cross-worker admission",statuses)
time.sleep(11)

# Successful authentication clears only the account's budget.
for _ in range(4):
    h.check(attempt(browser(),"resetuser","WrongPass123!")[0]==200,"failed attempt below account cap")
login("resetuser",password)
for _ in range(4):
    h.check(attempt(browser(),"resetuser","WrongPass123!")[0]==200,"successful login reset account budget")
login("resetuser",password)
for data in ({"username":["bad","shape"],"password":password},{"username":"loginstaff","password":["bad"]}):
    status,body,_,_=post(browser(),"login",data)
    h.check(status==200 and "login-form" in body,"malformed credential rejected without internal error")

# Guesses at the current-password change dialog use an independent budget
# keyed by the authenticated person, including alternative case in the URL.
cashier=login("loginstaff",password)
for _ in range(5):
    status,body,_,_=post(cashier,"home/save",{"current_password":"wrong","password":"NewFixture123!"})
    h.check(status==200 and not json.loads(body)["success"],"wrong current password rejected")
status,body,headers,_=post(cashier,"home/SaVe",{"current_password":password,"password":"NewFixture123!"})
h.check(status==429 and int(headers["Retry-After"])>0,"password-change guesses are throttled")
with cashier[0].open(h.base+"/home",timeout=20) as res:
    h.check("login-form" not in res.read().decode(),"rate limit does not revoke an otherwise valid session")

h.check(h.db("SELECT COUNT(*) FROM T_sales")==[["0"]],"no sale created by denied requests")
# An initialized database with a missing journal is not a public installation.
client=browser()
h.db("RENAME TABLE T_migrations TO T_migrations_login_fixture")
try:
    status,body,_,_=post(client,"migrate",{})
    h.check(status==503 and not json.loads(body)["success"],"missing migration journal does not authorize public initialization")
    h.check(h.db("SELECT COUNT(*) FROM T_employees") != [["0"]],"existing accounts preserved")
finally:
    h.db("RENAME TABLE T_migrations_login_fixture TO T_migrations")
print("Authentication hardening acceptance complete.")
