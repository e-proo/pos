#!/usr/bin/env python3
"""Multi-session revocation on a disposable migrated localhost POS test database. Use a test-only throttle capacity of 50 (or a sufficiently long interval)."""
import http.cookiejar
import importlib.util
import json
import re
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, Request

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees") == [["1"]]
sessions = {}

def new_browser(name):
    jar = http.cookiejar.CookieJar()
    sessions[name] = (build_opener(HTTPCookieProcessor(jar), h.LocalRedirect()), {}, jar)
    switch(name)

def switch(name):
    h.http, h.csrf_token, h.cookie = sessions[name]

def login(name, username, password, success=True):
    new_browser(name)
    page = h.request("login")
    page = h.post("login", {"username": username, "password": password}, page)
    h.check(("login-form" not in page) == success, name + " expected login")

def current(name):
    switch(name)
    h.check("login-form" not in h.request("home"), name + " is still authenticated")

def revoked(name, write=False):
    switch(name)
    if write:
        fields = {"item": "2000000000015", **h.csrf_token}
        req = Request(h.base + "/sales/add", data=urlencode(fields).encode(),
                      headers={"Content-Type":"application/x-www-form-urlencoded","X-Requested-With":"XMLHttpRequest"})
        try:
            h.http.open(req, timeout=15)
        except HTTPError as exc:
            h.check(exc.code == 401, name + " stale authenticated write rejected")
        else:
            raise AssertionError("stale write was accepted")
    page = h.request("home")
    h.check("login-form" in page, name + " revoked on the next request")

def employee(username, password, person_id=None, surname="Fixture"):
    switch("admin")
    fields = {"first_name":"Security", "last_name":surname, "username":username, "password":password,
              "phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"",
              "comments":"","language":"en:english","email":"","grant_home":"home","grant_sales":"sales",
              "grant_sales_stock":"sales_stock","menu_group_sales":"home"}
    route="employees/save" + ("/" + str(person_id) if person_id else "")
    return h.json_ok(h.post(route, fields, h.request("employees")), "employee saved")

login("admin", "admin", "pointofsale")
a = int(employee("security_a", "FirstPass123!")["id"])
b = int(employee("security_b", "OtherPass123!")["id"])
login("a-phone", "security_a", "FirstPass123!")
login("a-computer", "security_a", "FirstPass123!")
login("b-phone", "security_b", "OtherPass123!")
# Ordinary edits and failed password attempts must not invalidate valid sessions.
employee("security_a", "", a, "Renamed")
current("a-phone")
current("a-computer")
# Admin password reset invalidates both existing sessions, not other users.
employee("security_a", "SecondPass123!", a)
revoked("a-phone", write=True)
# Direct visit to login from a stale session should show a usable form.
switch("a-computer")
page=h.request("login")
h.check("login-form" in page, "stale direct login does not redirect to home")
page=h.post("login", {"username":"security_a","password":"SecondPass123!"}, page)
h.check("login-form" not in page, "re-authentication in old browser with new credential succeeds")
current("b-phone")
current("admin")
login("old-password", "security_a", "FirstPass123!", False)
login("a-new-phone", "security_a", "SecondPass123!")
# My account password change invalidates the caller as well as the other session.
switch("a-new-phone")
h.json_ok(h.post("home/save", {"current_password":"SecondPass123!","password":"ThirdPass123!"}, h.request("home")), "self password change")
revoked("a-new-phone", write=True)
revoked("a-computer")
current("b-phone")
login("a-phone2", "security_a", "ThirdPass123!")
login("a-computer2", "security_a", "ThirdPass123!")
# Employees/delete is the app's existing soft-disable path.
switch("admin")
h.json_ok(h.post("employees/delete", {"ids[]":[a]}, h.request("employees")), "disable employee")
h.check(h.db(f"SELECT deleted FROM T_employees WHERE person_id={a}") == [["1"]], "employee disabled in database")
revoked("a-phone2", write=True)
revoked("a-computer2")
login("disabled-login", "security_a", "ThirdPass123!", False)
current("b-phone")
current("admin")
h.check(h.db("SELECT COUNT(*) FROM T_sales") == [["0"]], "no sale posted by stale sessions")
# Closing one unrelated session does not terminate another user's account.
switch("b-phone")
page=h.request("home")
h.post("home/logout", {}, page)
revoked("b-phone")
current("admin")
