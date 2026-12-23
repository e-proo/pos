#!/usr/bin/env python3
"""Actual HTTP idle and absolute session expiration on a fresh disposable DB.
Set auth.idleSeconds=3 and auth.absoluteSeconds=8 only in the test environment.
"""
import http.cookiejar
import importlib.util
import re
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, Request

spec=importlib.util.spec_from_file_location("acceptance",Path(__file__).with_name("pos-phase1.py"))
h=importlib.util.module_from_spec(spec);spec.loader.exec_module(h)
assert __debug__ and urlsplit(h.base).hostname in ("localhost","127.0.0.1")
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*",h.schema)
assert h.db("SELECT DATABASE()")==[[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees")==[["1"]]

def login():
    h.cookie=http.cookiejar.CookieJar()
    h.http=build_opener(HTTPCookieProcessor(h.cookie),h.LocalRedirect())
    h.csrf_token={}
    page=h.request("login")
    started=time.monotonic()
    auth=h.post("login",{"username":"admin","password":"pointofsale"},page)
    h.check("login-form" not in auth,"valid session created")
    return started

def stale():
    req=Request(h.base+"/sales/add",data=urlencode({"item":"2000000000015",**h.csrf_token}).encode(),
                headers={"X-Requested-With":"XMLHttpRequest"})
    try:
        h.http.open(req,timeout=15)
    except HTTPError as exc:
        h.check(exc.code==401,"expired session denied from protected POST")
    else:
        raise AssertionError("expired session accepted protected POST")

login()
time.sleep(4)
stale()
h.check("login-form" in h.request("home"),"idle expiration redirects to login")

start=login()
alive=0
while time.monotonic()-start < 10:
    time.sleep(0.75)
    page=h.request("home")
    if "login-form" in page:
        elapsed=time.monotonic()-start
        h.check(6<=elapsed<=11 and alive>=3,"absolute expiration despite continuing activity",round(elapsed,2))
        break
    alive+=1
else:
    raise AssertionError("active session did not reach absolute deadline")
stale()
h.check(h.db("SELECT COUNT(*) FROM T_sales")==[["0"]],"expired requests made no sale")
print("Session lifespan acceptance complete.")
