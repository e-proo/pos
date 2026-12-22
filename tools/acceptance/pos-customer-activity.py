#!/usr/bin/env python3
"""Browser acceptance after the five-sale Phase 2 fixture, on a disposable database."""
import os
import re
from datetime import datetime
from decimal import Decimal
from pathlib import Path
from runpy import run_path
from urllib.parse import urlencode
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

fixture = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, check, urlsplit = (
    fixture[key] for key in ('base', 'schema', 'db', 'check', 'urlsplit')
)
check(urlsplit(base).scheme == 'http' and urlsplit(base).hostname in {'127.0.0.1', 'localhost'}
      and re.fullmatch(r'pos[a-z0-9_]*(?:test|acceptance)[a-z0-9_]*', schema)
      and db('SELECT DATABASE()') == [[schema]], 'disposable loopback database')
check(db('SELECT COUNT(*) FROM T_sales') == [['5']]
      and db('SELECT COUNT(*) FROM T_customer_collection_receipts') == [['2']],
      'exact Phase 2 transaction fixture')
customer_id = int(db('SELECT person_id FROM T_customers WHERE deleted=0 LIMIT 1')[0][0])
today = datetime.now(ZoneInfo('Asia/Aden')).date().isoformat()
tables = ('sales', 'sales_items', 'sales_payments', 'customer_receivables',
          'customer_collection_receipts', 'customer_return_credits', 'item_quantities')


def snapshot():
    return db('CHECKSUM TABLE ' + ', '.join('T_' + table for table in tables))


def number(text):
    match = re.search(r'-?\d[\d,]*(?:\.\d+)?', text)
    return Decimal(match[0].replace(',', '')) if match else None


before = snapshot()
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(
        executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),
        args=['--no-zygote', '--disable-dev-shm-usage'],
    )
    page = browser.new_page(service_workers='block')
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.goto(base + '/login')
    page.locator('#input-username').fill(os.environ.get('POS_TEST_USERNAME', 'admin'))
    page.locator('input[name=password]').fill(os.environ.get('POS_TEST_PASSWORD', 'pointofsale'))
    page.locator('#submit-button').click()
    page.wait_for_url(lambda url: not url.rstrip('/').endswith('/login'))

    assert page.goto(base + '/customers').ok
    expect(page.locator('#table')).to_be_visible()
    search = page.request.get(base + '/customers/search?search=TEST-P1&limit=20&offset=0&sort=last_name&order=asc')
    check(search.ok and int(search.json()['total']) == 1
          and page.request.get(base + '/customers/search').ok, 'customer list and search routes')
    check(page.goto(f'{base}/customers/profile/{customer_id}').ok, 'customer profile route')
    activity = f'{base}/customers/activity/{customer_id}'

    def open_activity(**filters):
        assert page.goto(activity + '?' + urlencode(filters)).ok

    def kpis():
        return [number(value) for value in page.locator('.people-kpis dd').all_inner_texts()]

    entries = page.locator('.people-activity-entry')
    # Optional separate legacy-style fixture: 200 less 10%, plus 18+9 external tax
    # and 3 cash rounding, excluding 5 inclusive tax. Original tender stays 200.
    paid_total = 210 if os.environ.get('POS_CUSTOMER_TAX_FIXTURE') == 'on' else 200
    expected = {
        'paid': ([1, 200, 0, paid_total], [paid_total, 200, None, None]),
        'credit': ([1, 0, 600, 600], [600, 0, 0, 400]),
        'mixed': ([1, 400, 600, 1000], [1000, 400, 600, 0]),
    }
    for sale_type, (summary, details) in expected.items():
        open_activity(kind='sales', type=sale_type, **{'from': today, 'to': today})
        expect(entries).to_have_count(1)
        amounts = [number(entries.first.locator(f'td[data-field={field}] bdi').inner_text()) for field in ('invoice_total','paid_at_sale','collected','remaining')]
        check(kpis() == summary and amounts == details, f'{sale_type} sale and original invoice total', (kpis(), amounts))

    open_activity(kind='collections')
    check(kpis() == [2, 600, 600, 0], 'two subsequent collections total 600')
    open_activity(kind='returns')
    check(kpis() == [2, 400, 200, 200, 0], 'two returns: 200 stock-return cash refund and 200 debt reduction')
    check({number(entry.locator('td[data-field=original_sale_id] bdi').inner_text()) for entry in entries.all()} == {2, 4},
          'returns refer to both original sales')

    open_activity(kind='sales', type='mixed', search='81201')
    expect(entries).to_have_count(1)
    open_activity(kind='sales', type='mixed', search='NO-MATCH')
    expect(entries).to_have_count(0)
    print('PASS invoice reference and sale-type filters compose', flush=True)

    statement = page.request.get(f'{base}/customers/statement/{customer_id}?format=json')
    check(statement.ok and statement.json()['outstanding'] == '400.00', 'new activity and established statement agree on 400')
    browser.close()

check(snapshot() == before, 'reading customer activity and statement leaves ledger and stock unchanged')
