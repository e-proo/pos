#!/usr/bin/env python3
"""CSRF-protected first installation; deliberately requires an empty disposable DB."""
import importlib.util
import json
import re
from pathlib import Path
from urllib.error import HTTPError

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
h.check(h.db("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()") == [["0"]], "fresh DB explicitly empty")
page = h.request("login")
h.check(bool(h.csrf_token), "fresh login token")
try:
    h.request("migrate", {})
    raise AssertionError("unprotected migration")
except HTTPError as exc:
    h.check(exc.code == 403, "fresh migration rejects missing token")
page = h.request("login")
h.check(bool(h.csrf_token), "fresh migration token reacquired")
result = json.loads(h.post("migrate", {}, page))
h.check(result.get("success") is True, "fresh migration succeeds with token", result.get("message"))
h.csrf_token.clear()
page = h.request("login")
h.check(bool(h.csrf_token), "login token refreshed after migration")
auth = h.post("login", {"username": "admin", "password": "pointofsale"}, page)
h.check("login-form" not in auth, "login after migration succeeds")
