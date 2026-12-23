#!/usr/bin/env python3
"""Check the framework upgrade on an explicitly disposable migrated loopback app."""
import http.cookiejar
import importlib.util
import os
import re
import secrets
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, Request

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
spec = importlib.util.spec_from_file_location("acceptance", HERE / "pos-phase1.py")
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
assert __debug__ and urlsplit(h.base).scheme == "http"
assert urlsplit(h.base).hostname in ("127.0.0.1", "localhost")
assert re.fullmatch(r"pos_[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*", h.schema)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT COUNT(*) FROM T_employees") == [["1"]]

php = os.environ.get("POS_PHP", "php")
check = h.check
versions = subprocess.check_output([php, "-r", 'require "vendor/autoload.php"; echo CodeIgniter\\CodeIgniter::CI_VERSION, "\\n", Composer\\InstalledVersions::getPrettyVersion("masterminds/html5");'], cwd=ROOT, text=True).splitlines()
check(tuple(map(int, versions[0].split("."))) >= (4, 7, 7), "installed CodeIgniter meets patched floor")
check(tuple(map(int, versions[1].lstrip("v").split("."))) >= (2, 12, 0), "installed HTML5 meets patched floor")

# Discover the site's real session ID size using a server-issued anonymous session;
# a separately chosen previously unissued ID must not be accepted by PHP's strict mode.
h.request("login")
issued = next(c for c in h.cookie if c.name == "ospos_session")
chosen = secrets.token_hex((len(issued.value) + 1) // 2)[:len(issued.value)]
assert chosen != issued.value and re.fullmatch(r"[A-Za-z0-9,-]+", chosen)
check(h.db(f"SELECT COUNT(*) FROM T_sessions WHERE id='{chosen}'") == [["0"]], "anonymous test ID not issued by the server")
jar = http.cookiejar.CookieJar()
host = urlsplit(h.base).hostname
jar.set_cookie(http.cookiejar.Cookie(0, "ospos_session", chosen, None, False, host, False, False, "/", True, False, None, True, None, None, {}, False))
client = build_opener(HTTPCookieProcessor(jar), h.LocalRedirect())
with client.open(Request(h.base + "/login"), timeout=15) as response:
    html = response.read().decode("utf-8", errors="replace")
check("login-form" in html, "unissued session remains anonymous")
replaced = next(c.value for c in jar if c.name == "ospos_session")
check(replaced != chosen, "framework replaces unissued session ID")
check(h.db(f"SELECT COUNT(*) FROM T_sessions WHERE id='{chosen}'") == [["0"]], "unissued session never created in database")
check("login-form" in h.request("login"), "server-issued anonymous session still usable")

# Exercise the actual backend PDF helper, which uses the transitive HTML5 parser.
# No external media, SMTP, or WhatsApp; only a self-contained local test document.
with tempfile.TemporaryDirectory() as tmp:
    out = Path(tmp) / "attachment.pdf"
    code = '''require "vendor/autoload.php"; require "app/Helpers/dompdf_helper.php";
$html = '<!doctype html><html lang="ar"><head><meta charset="UTF-8"></head><body><h1>POS FRAMEWORK UPGRADE 12345</h1><p dir="rtl">كشف حساب</p><table><tr><td>150</td><td>50</td></tr></table></body></html>';
file_put_contents($argv[1], create_pdf($html));'''
    subprocess.run([php, "-r", code, str(out)], cwd=ROOT, check=True)
    check(out.read_bytes().startswith(b"%PDF-"), "Dompdf renders a local HTML5 document into PDF")
    text = subprocess.check_output(["pdftotext", str(out), "-"], text=True)
    check("POS FRAMEWORK UPGRADE 12345" in text and "150" in text and "50" in text, "PDF attachment preserves expected text and amounts")

print("Framework security upgrade acceptance complete.")
