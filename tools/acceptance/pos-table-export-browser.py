#!/usr/bin/env python3
"""Verify the existing download menus against an isolated Arabic POS demo."""
import csv
import io
import json
import os
import re
import subprocess
import unicodedata
from datetime import datetime, timedelta
from pathlib import Path
from tempfile import TemporaryDirectory
from urllib.parse import urlsplit
from xml.etree import ElementTree as ET
from zipfile import ZipFile
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

BASE = os.environ["POS_URL"].rstrip("/")
assert urlsplit(BASE).scheme == "http" and urlsplit(BASE).hostname in ("127.0.0.1", "localhost")
TODAY = datetime.now(ZoneInfo("Asia/Aden")).date()
FROM = TODAY - timedelta(days=30)
NS = {"s": "http://schemas.openxmlformats.org/spreadsheetml/2006/main"}
EXTRA_FORMATS = os.environ.get("POS_TEST_EXTRA_EXPORT_FORMATS") == "on"


def download(page, fmt, path):
    page.locator(".export button").click()
    with page.expect_download() as result:
        page.locator(f'.export [data-type="{fmt}"]').click()
    result.value.save_as(path)
    assert not result.value.failure(), (fmt, result.value.failure())
    return path.read_bytes()


def pdf_words(path):
    result = subprocess.run(["pdftotext", "-bbox", str(path), "-"], capture_output=True, check=True)
    root = ET.fromstring(result.stdout)
    return [
        (float(word.attrib["xMin"]), float(word.attrib["yMin"]), unicodedata.normalize("NFKC", word.text or ""))
        for word in root.findall(".//{*}word")
    ]


def verify_pdf(path, expected, headers):
    words = pdf_words(path)
    assert words, path
    assert any(expected in text or expected in text[::-1] for _, _, text in words), (path, expected, words[:20])
    top = min(y for _, y, _ in words)
    band = [(x, text) for x, y, text in words if y < top + 7]
    left_token, right_token = headers
    if left_token and right_token:
        left = min(x for x, word in band if left_token in word or left_token in word[::-1])
        right = max(x for x, word in band if right_token in word or right_token in word[::-1])
        assert left < right, (left_token, right_token, band)
    fonts = subprocess.check_output(["pdffonts", str(path)], text=True, stderr=subprocess.DEVNULL)
    assert re.search(r"POSDejaVuSans\s+CID TrueType\s+Identity-H\s+yes", fonts), path


def verify_workbook(data, expected):
    with ZipFile(io.BytesIO(data)) as zipped:
        sheet = ET.fromstring(zipped.read("xl/worksheets/sheet1.xml"))
    assert sheet.find(".//s:sheetView", NS).get("rightToLeft") == "1"
    assert any(expected in (value.text or "") for value in sheet.findall(".//s:v", NS))


with TemporaryDirectory() as files, sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get("POS_CHROMIUM_EXECUTABLE"),
        args=["--no-zygote", "--disable-dev-shm-usage", "--no-proxy-server"],
    )
    page = browser.new_page(accept_downloads=True, viewport={"width": 1440, "height": 900})
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.goto(f"{BASE}/login")
    page.locator("#input-username").fill(os.environ["POS_TEST_USERNAME"])
    page.locator("input[name=password]").fill(os.environ["POS_TEST_PASSWORD"])
    page.locator("#submit-button").click()
    page.wait_for_url(lambda url: not urlsplit(url).path.rstrip("/").endswith("/login"), wait_until="load")

    for endpoint, value, headers in [
        ("items", "حليب", ("الكمية", "الصنف")),
        ("suppliers", "التجريبي", (None, None)),
        ("customers", "أحمد", (None, None)),
        (f"reports/summary_items/{FROM}/{TODAY}/all/all", "حليب", (None, None)),
        (f"reports/detailed_sales/{FROM}/{TODAY}/all/all", "أحمد", (None, None)),
    ]:
        response = page.goto(f"{BASE}/{endpoint}")
        assert response and response.ok, (endpoint, page.url, page.title())
        expect(page.locator("html")).to_have_attribute("dir", "rtl")
        expect(page.locator("#table tbody")).to_contain_text(value)
        excel = "excel" if endpoint in ("items", "suppliers", "customers") else "xlsx"
        expected_formats = ["pdf", excel] + (["csv", "json", "xml", "txt", "sql"] if EXTRA_FORMATS else [])
        page.locator(".export button").click()
        menu = page.locator(".export [data-type]:visible")
        expect(menu).to_have_count(len(expected_formats))
        visible_formats = menu.evaluate_all("(nodes) => nodes.map(node => node.dataset.type)")
        assert set(visible_formats) == set(expected_formats), (endpoint, visible_formats)
        page.locator(".export button").click()
        for fmt in ("pdf", excel, *(("csv",) if EXTRA_FORMATS else ())):
            file = Path(files) / fmt
            data = download(page, fmt, file)
            if fmt == "pdf":
                verify_pdf(file, value, headers)
            elif fmt == "csv":
                assert data.startswith(b"\xef\xbb\xbf")
                assert any(value in cell for row in csv.reader(io.StringIO(data.decode("utf-8-sig"))) for cell in row)
            elif fmt == "excel":
                html = data.decode("utf-8-sig")
                assert "DisplayRightToLeft" in html and value in html
            else:
                verify_workbook(data, value)
        if endpoint == "items" and EXTRA_FORMATS:
            for fmt in ("json", "xml", "txt", "sql"):
                data = download(page, fmt, Path(files) / fmt).decode("utf-8-sig")
                if fmt == "json":
                    assert json.loads(data)
                assert value in data, fmt
        print(f"PASS {endpoint}", flush=True)

    base = f"{BASE}/purchase-supplier-reports"
    query = f"?from={FROM}&through={TODAY}"
    response = page.goto(base + query)
    assert response and response.ok
    expect(page.locator('.report-actions a[href*="purchase-supplier-reports/export"]')).to_have_count(int(EXTRA_FORMATS))
    expect(page.locator('.report-actions a[href*="purchase-supplier-reports/print"]')).to_be_visible()
    response = page.request.get(base + "/export" + query)
    assert response.ok and response.body().startswith(b"\xef\xbb\xbf"), response.status
    assert "مورد الألبان" in response.body().decode("utf-8-sig")
    response = page.goto(base + "/print" + query)
    assert response and response.ok
    expect(page.locator("html")).to_have_attribute("dir", "rtl")
    expect(page.get_by_text("مورد الألبان التجريبي", exact=True).first).to_be_visible()
    assert not errors, errors
    print("PASS supplier CSV and browser print", flush=True)
