"""Focused acceptance against a disposable seeded grocery lab only."""
import os
import subprocess

from playwright.sync_api import expect, sync_playwright

assert os.environ.get("POS_REPORTS_TEST_LAB") == "disposable"
assert os.environ.get("POS_ACCEPTANCE_DATABASE") == "ospos_demo"
base = os.environ["POS_URL"].rstrip("/")
assert base.startswith("http://127.0.0.1:")
cli = os.environ["POS_DB_CLI"]


def sql(query):
    return subprocess.check_output([cli, "-N", "-B", "-e", query], text=True).strip()


assert sql("SELECT DATABASE()") == "ospos_demo"
item = int(sql("SELECT MIN(item_id) FROM ospos_items WHERE deleted=0 AND stock_type=0 AND item_type=0 AND qty_per_pack=1 AND COALESCE(low_sell_item_id,0) IN (0,item_id)"))
location = int(sql("SELECT MIN(location_id) FROM ospos_stock_locations WHERE deleted=0"))
sql(f"""
UPDATE ospos_item_quantities SET quantity=0;
UPDATE ospos_items SET cost_price=14400 WHERE item_id={item};
REPLACE INTO ospos_item_quantities (item_id, location_id, quantity) VALUES ({item},{location},2);
REPLACE INTO ospos_fx_retail_sources (item_id,currency_code,source_cost,source_reference,source_unit_label,source_unit_qty,margin_kind,margin_target,revision,actor_id,changed_at)
SELECT item_id,'SAR',33,'Currency browser fixture',pack_name,1,'fixed',600,1,1,NOW() FROM ospos_items WHERE item_id={item};
INSERT INTO ospos_stock_locations (deleted,location_name,is_default,sort_order) VALUES (0,'Unpermitted currency fixture',0,99);
INSERT INTO ospos_item_quantities (item_id,location_id,quantity) VALUES ({item},LAST_INSERT_ID(),999);
""")
private_location = int(sql("SELECT MAX(location_id) FROM ospos_stock_locations WHERE location_name='Unpermitted currency fixture'"))

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=os.environ["POS_CHROMIUM_EXECUTABLE"], args=["--no-sandbox", "--no-zygote"])
    page = browser.new_page(viewport={"width": 1280, "height": 900})
    errors = []
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.goto(base + "/login")
    page.fill("#input-username", os.environ["POS_TEST_USERNAME"])
    page.fill("[name=password]", os.environ["POS_TEST_PASSWORD"])
    page.click("#submit-button")
    page.wait_for_url("**/home")
    breakdown = page.locator("[data-rw-summary=inventory_currency_breakdown]")
    total = page.locator("[data-rw-summary=total_inventory_value]")
    for width in (1280, 390):
        page.set_viewport_size({"width": width, "height": 900})
        response = page.goto(base + "/reports/inventory_summary/all/more_than_zero")
        assert response.status == 200
        expect(breakdown).to_be_visible()
        expect(breakdown.locator(".rw-kpi")).to_have_count(4)
        cards = breakdown.locator(".rw-kpi")
        # Numeric strings use Western or Arabic-Indic digits based on locale.
        def normalize(value):
            return value.translate(str.maketrans("٠١٢٣٤٥٦٧٨٩", "0123456789")).replace("٬", ",")
        assert "66" in normalize(cards.nth(1).locator("strong").inner_text())
        assert "28,800" in normalize(total.locator("strong").inner_text())
        assert "28,800" in normalize(cards.nth(1).locator("small").inner_text())
        assert "Unpermitted currency fixture" not in page.locator("body").inner_text()
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
        assert breakdown.locator(".rw-kpi").evaluate_all("cards => cards.every(c => c.scrollWidth <= c.clientWidth)")
        page.locator("#toggleCostProfitButton").click()
        expect(breakdown).to_be_hidden()
        expect(total).to_be_hidden()
        page.locator("#toggleCostProfitButton").click()
        expect(breakdown).to_be_visible()
        expect(total).to_be_visible()
        page.screenshot(path=f"/tmp/pos-inventory-currency-{width}.png")
        print(f"PASS {width}px currency totals, no horizontal overflow, hide/show")
    page.goto(base + f"/reports/inventory_summary/{private_location}/all")
    expect(breakdown).to_be_visible()
    expect(breakdown.locator(".rw-kpi").nth(1).locator("strong")).to_have_text("0.00 SAR")
    assert "Unpermitted currency fixture" not in page.locator("body").inner_text()
    assert not errors, errors
    print("PASS unauthorized location cannot be accessed directly")
    browser.close()
