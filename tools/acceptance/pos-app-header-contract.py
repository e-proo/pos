#!/usr/bin/env python3
"""Structural design contract; complements the real browser acceptance."""
from pathlib import Path
import re

root = Path(__file__).resolve().parents[2]
views = root / "app/Views"
header = (views / "partial/header.php").read_text()
partial = views / "partial/pos_app_header.php"
shared = root / "public/css/pos-app-header.css"
assert partial.is_file() and shared.is_file()
assert re.search(r"<\?php if \(\$modern\): \?>\s*<\?= view\('partial/pos_app_header'", header), (
    "The shared app header must render for ALL modern pages, not a page-layout flag."
)
assert "BuiltAssetTags::versionedUrl('css/pos-app-header.css')" in header
assert "BuiltAssetTags::versionedUrl('js/pos-modern.js')" in header
for path in views.rglob("*.php"):
    source = path.read_text(encoding="utf-8")
    if path != views / "partial/header.php":
        assert "view('partial/pos_app_header'" not in source, f"Competing app header caller: {path}"
    if path != partial:
        assert 'class="pos-app-quick"' not in source, f"Competing quick navigation: {path}"
        assert not re.search(r'<header\b[^>]*class=["\'][^"\']*\bpos-app-header\b', source), f"Competing header markup: {path}"
    assert "pos_sales_topbar" not in source and "pos_modern_navigation" not in source, f"Obsolete modern header: {path}"
for path in (root / "public/css").glob("pos-*.css"):
    if path != shared:
        # Header-height is a layout token, not a selector override. Header
        # styling (including its breakpoint geometry) must remain centralized.
        assert not re.search(r'\.pos-app-(?:header|brand|meta|user|store|menu|shift|quick)\b', path.read_text()), f"Page-local header override: {path}"
print("PASS shared authenticated header and single styling contract")
