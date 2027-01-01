#!/usr/bin/env python3
"""HTTP and database acceptance for POS cash shifts. Use only an empty, disposable loopback schema."""
import datetime
import http.cookiejar
import importlib.util
import os
import re
import secrets
import uuid
from decimal import Decimal
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlsplit
from urllib.request import HTTPCookieProcessor, build_opener

spec = importlib.util.spec_from_file_location("acceptance", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

assert urlsplit(h.base).scheme == "http" and urlsplit(h.base).hostname in {"localhost", "127.0.0.1"}
assert re.fullmatch(r"pos_[a-z0-9_]*test[a-z0-9_]*", h.schema)
assert re.fullmatch(r"[A-Za-z0-9_]+", h.prefix)
assert h.db("SELECT DATABASE()") == [[h.schema]]
assert h.db("SELECT (SELECT COUNT(*) FROM T_sales), (SELECT COUNT(*) FROM T_pos_cash_drawers), (SELECT COUNT(*) FROM T_items)") == [["0", "0", "0"]]
sessions = {}
test_locale = os.environ.get("POS_CASH_TEST_LOCALE", "ar-EG")
assert test_locale in {"ar-EG", "ar-LB"}
test_language = test_locale + ":arabic"


def switch(username):
    if username not in sessions:
        jar = http.cookiejar.CookieJar()
        h.http = build_opener(HTTPCookieProcessor(jar), h.LocalRedirect())
        h.csrf_token = {}
        login = h.request("login")
        auth = h.post("login", {"username": username, "password": "pointofsale" if username == "admin" else "CashierTest123!"}, login)
        h.check('id="login-form"' not in auth, f"authenticated {username}")
        sessions[username] = (h.http, h.csrf_token)
    h.http, h.csrf_token = sessions[username]


def forbidden(fn, status):
    try:
        fn()
    except HTTPError as exc:
        return exc.code == status
    return False


def act(path, fields):
    return h.post("cash_drawers/" + path, fields, h.request("cash_drawers"))


def scalar(query):
    return h.db(query)[0][0]


def total(shift, channel):
    return Decimal(scalar(f"SELECT COALESCE(SUM(amount),0) FROM T_pos_cash_movements WHERE shift_id={shift} AND channel='{channel}'"))


def checkout(method="cash", tender="", intent="pay", customer=None, reuse_cart=False):
    page = h.request("sales")
    if not reuse_cart:
        if customer:
            page = h.post("sales/selectCustomer", {"customer": customer}, page)
        page = h.post("sales/add", {"item": "2000000000015"}, page)
    form = h.fdata(page, "buttons_form")
    form.update({"checkout_amount": tender, "checkout_method": method, "checkout_intent": intent})
    return h.post("sales/complete", form, page), form


switch("admin")
config = h.request("config")
locale = h.fdata(config, "locale_config_form")
locale.update({"language":test_language,"number_locale":"en_US","currency_symbol":"ر.ي","currency_code":"YER",
               "timezone":"Asia/Aden","dateformat":"Y-m-d","timeformat":"H:i:s","currency_decimals":"0","quantity_decimals":"0",
               "tax_decimals":"2","cash_decimals":"0","country_codes":"YE","payment_reference_code_min":"3","payment_reference_code_max":"40"})
locale.pop("date_or_time_format", None)
h.json_ok(h.post("config/saveLocale", locale, config), "Arabic and YER fixture")
for username in ("cashier_a", "cashier_b"):
    h.json_ok(h.post("employees/save", {
        "first_name": "Fixture", "last_name": username, "username": username, "password": "CashierTest123!",
        "phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"",
        "language": test_language, "grant_home": "home", "grant_sales": "sales", "grant_sales_stock": "sales_stock",
        "menu_group_sales": "home", "stock_location": "1",
    }, h.request("employees")), f"created {username}")
a, b = [int(row[0]) for row in h.db("SELECT person_id FROM T_employees WHERE username LIKE 'cashier_%' ORDER BY username")]
loc = scalar("SELECT location_id FROM T_stock_locations WHERE deleted=0")
h.json_ok(h.post("items/save", {"name":"Fixture Milk","category":"Fixture","item_number":"2000000000015","description":"",
                               "tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,
                               "unit_price":200,"cost_price":150,"reorder_level":0,"pack_name":"piece", f"quantity_{loc}":25},
                  h.request("items")), "sale fixture")
customer = h.json_ok(h.post("customers/save", {"first_name":"Fixture","last_name":"Customer","discount":"","package_id":"", "email":"","phone_number":"","address_1":"","address_2":"","city":"","state":"","zip":"","country":"","comments":"","tax_id":"","account_number":"","company_name":"",
                                               "sales_tax_code_id":"","date":datetime.datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
                                               "employee_id":1}, h.request("customers")), "credit customer")["id"]
# An invoice predates activation. The later collection must belong to the actual collecting shift.
old, _ = checkout(tender="0", intent="credit", customer=customer)
h.check("receipt_wrapper_58" in old, "unconfigured installation retains legacy checkout")
old_id = int(scalar("SELECT MAX(sale_id) FROM T_sales"))
h.check(scalar("SELECT COUNT(*) FROM T_pos_cash_movements") == "0", "no synthetic backfill of original sales")

h.check("pos-drawers" in h.request("cashups"), "legacy menu URL opens the new workspace")
h.check('name="drawer_id" value="0"' in h.request("cash_drawers"), "manager can create the first drawer")
act("configure", {"name":"Fixture drawer A", "employee_id":a, "sale_default":"1"})
act("configure", {"name":"Fixture drawer B", "employee_id":b, "withdraw_default":"1"})
drawer_a, drawer_b = [int(row[0]) for row in h.db("SELECT id FROM T_pos_cash_drawers ORDER BY id")]
h.check(drawer_a != drawer_b, "two separate drawers configured")
switch("cashier_a")
page = h.request("cash_drawers")
h.check("Fixture drawer A" in page and "Fixture drawer B" not in page, "cashier sees their own drawer only", None if "Fixture drawer A" in page else h.clean(page)[-650:])
h.check('name="opening_cash"' in page and 'name="employee_id"' not in page, "idle cashier can open but cannot configure")
h.check(forbidden(lambda: act("configure", {"name":"Blocked"}), 403), "cashier cannot configure drawers")
h.check(forbidden(lambda: act("open", {"drawer_id":drawer_b, "opening_cash":"0"}), 404), "cashier cannot open another drawer")
blocked, _ = checkout()
h.check("receipt_wrapper_58" not in blocked and int(scalar("SELECT COUNT(*) FROM T_sales")) == 1, "no sale or fallback when shift not open")
act("open", {"drawer_id":drawer_a,"opening_cash":"١٠٠٠٠"})
act("open", {"drawer_id":drawer_a,"opening_cash":"0"})
shift_a = int(scalar(f"SELECT id FROM T_pos_cash_shifts WHERE drawer_id={drawer_a}"))
h.check(scalar("SELECT COUNT(*) FROM T_pos_cash_shifts") == "1", "duplicate open prevented")
live = h.request("cash_drawers")
h.check("action=close" in h.unescape(live) and 'name="opening_cash"' not in live, "active drawer switches to shift actions")
review = h.request(f"cash_drawers?shift={shift_a}&action=close")
h.check('id="drawer-close" open' in review and review.count('data-expected=') == 3
        and 'name="version"' in review, "direct close opens the three-channel comparison with version protection")
result, replay = checkout(tender="250", reuse_cart=True)
h.check("receipt_wrapper_58" in result and total(shift_a, "cash") == Decimal(200), "cash sale records net of change in assigned drawer")
h.check("receipt_wrapper_58" in h.post("sales/complete", replay) and total(shift_a, "cash") == Decimal(200), "sale retry does not duplicate ledger movement")
price, _ = checkout(tender="50", intent="credit", customer=customer)
h.check("receipt_wrapper_58" in price and total(shift_a, "cash") == Decimal(250) and total(shift_a, "debt") == Decimal(150), "partial credit separates cash and debt")
switch("admin")
act("open", {"drawer_id":drawer_b, "opening_cash":"0"})
shift_b = int(scalar(f"SELECT id FROM T_pos_cash_shifts WHERE drawer_id={drawer_b}"))
h.check(scalar(f"SELECT opened_by_id FROM T_pos_cash_shifts WHERE id={shift_b}") == "1", "manager can operate the second drawer")
request = h.request(f"collections/collect/{old_id}")
receipt = h.post(f"collections/collect/{old_id}", {"amount":"100","request_key":str(uuid.uuid4())}, request)
h.check(total(shift_a, "cash") == Decimal(350) and "receipt" in receipt.lower(), "prior invoice collection uses the current collection shift")
h.post("office/payment-methods", {"bank":"1","check":"1"}, h.request("office/payment-methods"))
bank, _ = checkout("bank")
h.check("receipt_wrapper_58" in bank and total(shift_a, "bank") == Decimal(200) and total(shift_b, "bank") == 0, "manager sale uses default sale drawer, not the withdrawal drawer", (total(shift_a,"bank"), total(shift_b,"bank"), re.findall(r"alert-danger[^>]*>([^<]*)", bank), h.db("SELECT kind,channel,amount FROM T_pos_cash_movements ORDER BY id")))
h.post("office/payment-methods", {"bank":"0","check":"1"}, h.request("office/payment-methods"))
denied, _ = checkout("bank")
h.check("receipt_wrapper_58" not in denied and total(shift_a, "bank") == Decimal(200), "disabled bank option rejected by server")
check, _ = checkout("check", reuse_cart=True)
h.check("receipt_wrapper_58" in check and total(shift_a, "check") == Decimal(200), "check remains separately configurable")
# A deposit in B followed by a withdrawal through the configured default. Replaying either is safe.
move = {"shift_id":shift_b,"kind":"deposit","amount":"80","note":"Fixture change","operation_key":uuid.uuid4().hex}
act("movement", move)
act("movement", move)
today = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=3))).date().isoformat()
supplier_fields = dict.fromkeys(('email','phone_number','address_1','address_2','city','state','zip','country',
                                 'comments','gender','agency_name','category','account_number','tax_id'), '')
supplier_fields.update(first_name='Fixture', last_name='Supplier', company_name='Shift supplier')
supplier = int(h.json_ok(h.post('suppliers/save', supplier_fields, h.request('suppliers')), 'supplier fixture')['id'])
reference = 'SHIFT-SUPPLIER'
fields = ['invoice_reference','supplier_id','invoice_date','invoice_total','historical_yer_total','currency_code',
          'status','yer_per_unit','recorded_at','recorded_by','posted_at']
values = [f"'{reference}'",str(supplier),f"'{today}'",'20','20',"'YER'","'posted'",'1','NOW()','1','NOW()']
h.db(f"INSERT INTO T_purchase_currency_invoices ({','.join(fields)}) VALUES ({','.join(values)})")
invoice = int(scalar(f"SELECT invoice_id FROM T_purchase_currency_invoices WHERE invoice_reference='{reference}'"))
path = f'supplier-payables/invoice/{invoice}'
form = h.fdata(h.request(path), 'supplier-payment-form')
form.update(invoice_amount='20', payment_amount='20', payment_method='cash', payment_currency='YER', reference='Fixture supplier cash')
h.post(path + '/open', form)
h.check(total(shift_b,"cash") == Decimal(60), "supplier cash payment is counted in the default withdrawal shift")
payment = int(scalar(f"SELECT payment_id FROM T_purchase_supplier_payments WHERE invoice_id={invoice}"))
h.post(f'{path}/reverse/{payment}', {'request_key':secrets.token_hex(24), 'payment_date':today, 'reason':'Fixture supplier cash reversal'})
h.check(total(shift_b,"cash") == Decimal(80), "supplier cash reversal offsets the correct shift")
# A foreign invoice must allocate in SAR but debit only actual YER from the configured withdrawal shift.
act("movement", {"shift_id":shift_b,"kind":"deposit","amount":"10000","note":"SAR payment fixture funding","operation_key":uuid.uuid4().hex})
reference = 'SHIFT-SUPPLIER-SAR'
values = [f"'{reference}'",str(supplier),f"'{today}'",'100','45000',"'SAR'","'posted'",'450','NOW()','1','NOW()']
h.db(f"INSERT INTO T_purchase_currency_invoices ({','.join(fields)}) VALUES ({','.join(values)})")
invoice = int(scalar(f"SELECT invoice_id FROM T_purchase_currency_invoices WHERE invoice_reference='{reference}'"))
path = f'supplier-payables/invoice/{invoice}'
form = h.fdata(h.request(path), 'supplier-payment-form')
form.update(first_payment_mode='1', invoice_amount='20', payment_amount='10000', payment_method='cash',
            payment_currency='YER', reference='Fixture supplier SAR cash')
form.pop('actual_yer_amount', None)  # JS disables this irrelevant field when the actual tender is YER.
h.post(path + '/open', form)
h.post(path + '/open', form)
h.check(total(shift_b, "cash") == Decimal(80) and
        h.db(f"SELECT invoice_amount,payment_amount,actual_yer_amount FROM T_purchase_supplier_payments WHERE invoice_id={invoice}") ==
        [['20.0000','10000.0000','10000.0000']],
        "20 SAR reduces supplier debt; actual cash reduces withdrawal shift by exactly 10000 YER once")
h.check('80.0000 SAR' in h.request(path), "supplier SAR balance is 80 after allocating 20 SAR")
payment = int(scalar(f"SELECT payment_id FROM T_purchase_supplier_payments WHERE invoice_id={invoice}"))
h.post(f'{path}/reverse/{payment}', {'request_key':secrets.token_hex(24), 'payment_date':today, 'reason':'Fixture supplier SAR cash reversal'})
h.check(total(shift_b, "cash") == Decimal(10080), "SAR cash payment reversal restores exact YER movement")
act("movement", {"shift_id":shift_b,"kind":"withdraw","amount":"10000","note":"Remove SAR fixture funding","operation_key":uuid.uuid4().hex})

h.db("INSERT INTO T_expense_categories (category_name,category_description,deleted) VALUES ('Shift fixture','Test',0)")
category = scalar("SELECT expense_category_id FROM T_expense_categories WHERE category_name='Shift fixture'")
expense_form_page = h.request("expenses/view")
expense_form = h.fdata(expense_form_page, "expenses_edit_form")
payment_select = re.search(r'<select\b[^>]*name="payment_type"[^>]*>(.*?)</select>', expense_form_page, re.S)
h.check(payment_select is not None, "expense form renders its payment options")
payment_options = [h.unescape(value) for value in re.findall(r'<option\b[^>]*value="([^"]+)"', payment_select.group(1))]
h.check({"نقدى", "شيك", "مستحق"} <= set(payment_options), "using the actual Arabic expense form payment values", payment_options)
bank, wallet = payment_options[-2:]
h.check([bank, wallet] == ["تحويل بنكي", "محفظة إلكترونية"], "bank and wallet are separate localized form options")


def expense_fields(tender, amount, description):
    return expense_form | {
        "date": today + " 12:00:00", "amount": str(amount), "tax_amount": "0",
        "description": description, "employee_id": "1", "supplier_id": "",
        "supplier_tax_code": "", "expense_category_id": category, "payment_type": tender,
    }


for tender, amount, channel, label in [
    ("نقدى", 10, "cash", "cash"), (bank, 12, "bank", "bank"),
    (wallet, 3, "bank", "wallet"), ("شيك", 4, "check", "check"),
    ("مستحق", 6, "other", "deferred"),
    ("بطاقة إئتمانية", 7, "bank", "credit card"), ("بطاقة خصم", 8, "bank", "debit card"),
]:
    record = h.json_ok(h.post("expenses/save", expense_fields(tender, amount, "Fixture " + label),
                              expense_form_page), "saved " + label + " expense")
    moves = h.db("SELECT shift_id, channel, amount FROM T_pos_cash_movements "
                 f"WHERE kind='expense' AND source_id={int(record['id'])}")
    h.check(len(moves) == 1 and moves[0][:2] == [str(shift_b), channel]
            and Decimal(moves[0][2]) == -amount, label + " expense posts once to the right shift and channel", moves)
h.check(total(shift_b, "cash") == Decimal(70), "only the cash expense reduces drawer cash")
h.check([total(shift_b, channel) for channel in ("bank", "check", "other", "debt")] == [-30, -4, -6, 0],
        "noncash expenses are separated and deferred expenses do not become customer debt")
detail = h.request(f"cash_drawers?shift={shift_b}")
h.check(all(label in detail for label in ("مصروفات المحافظ والبنوك", "مصروفات مدفوعة بشيكات", "مصروفات آجلة وأخرى")),
        "shift detail displays the noncash breakdown")
act("movement", {"shift_id":0,"kind":"withdraw","amount":"70","note":"Fixture withdrawal","operation_key":uuid.uuid4().hex})
h.check(total(shift_b,"cash") == 0 and total(shift_a,"cash") == Decimal(350), "default withdrawal is isolated and deposit retry is idempotent")
switch("cashier_a")
h.check(forbidden(lambda: h.request(f"cash_drawers?shift={shift_b}"), 404), "another employee's private shift detail is denied")
h.check(forbidden(lambda: act("close", {"shift_id":shift_b,"counted_cash":"0","version":2}), 404), "cannot close a different drawer")
closing = f"SELECT version FROM T_pos_cash_shifts WHERE id={shift_a}"
version = int(scalar(closing))
act("close", {"shift_id":shift_a,"counted_cash":"10350","version":version-1})
h.check(scalar(f"SELECT closed_at IS NULL FROM T_pos_cash_shifts WHERE id={shift_a}") == "1", "stale reconciliation rejected")
act("close", {"shift_id":shift_a,"counted_cash":"10340","version":version})
h.check(scalar(f"SELECT closed_at IS NULL FROM T_pos_cash_shifts WHERE id={shift_a}") == "1", "cash discrepancy requires a reason")
act("close", {"shift_id":shift_a,"counted_cash":"10340","counted_bank":"200","counted_check":"200","version":version,"note":"Fixture variance 10"})
values = h.db(f"SELECT expected_cash,counted_cash,expected_bank,counted_bank,expected_check,counted_check,closed_by_id FROM T_pos_cash_shifts WHERE id={shift_a}")[0]
h.check([Decimal(v) for v in values] == [10350,10340,200,200,200,200,a], "close snapshots expected/counts separately and records actor", values)
closed = h.request(f"cash_drawers?shift={shift_a}")
h.check(not re.search(r'action="[^"]*/cash_drawers/(close|movement)"', closed), "closed shift renders read-only")
h.check('name="counted_cash"' not in closed and 'name="operation_key"' not in closed
        and "Fixture variance 10" in closed, "closed shift shows the note without movement or close controls")
switch("admin")
version_b = scalar(f"SELECT version FROM T_pos_cash_shifts WHERE id={shift_b}")
act("close", {"shift_id":shift_b,"counted_cash":"0","counted_bank":"-30","counted_check":"-4","version":version_b})
closing_b = h.db(f"SELECT counted_cash,counted_bank,counted_check FROM T_pos_cash_shifts WHERE id={shift_b}")[0]
h.check([Decimal(v) for v in closing_b] == [0, -30, -4], "close accepts signed noncash net without changing counted cash")
before_expenses = scalar("SELECT COUNT(*) FROM T_expenses")
closed_post = h.post("expenses/save", expense_fields(bank, 1, "Must not post"), expense_form_page)
h.check(h.json.loads(closed_post).get("success") is False
        and scalar("SELECT COUNT(*) FROM T_expenses") == before_expenses,
        "a closed withdrawal shift rejects the expense without partial writes", closed_post)
h.check("Fixture drawer A" in h.request("cash_drawers?tab=history") and "Fixture drawer B" in h.request("cash_drawers?tab=history"), "manager history shows both shifts")
print("Cash shift acceptance complete.")
