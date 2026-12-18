#!/usr/bin/env python3
"""Run after POS phase 2 on its disposable, loopback fixture; never against store data."""
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError

globals().update({
    k: v for k, v in run_path(str(Path(__file__).with_name("pos-phase1.py"))).items()
    if not k.startswith("__")
})


def expect_status(status, operation):
    try:
        operation()
    except HTTPError as error:
        check(error.code == status, f"HTTP {status}", error.code)
        return
    raise AssertionError(f"Expected HTTP {status}")


def go():
    check(urlsplit(base).scheme == "http" and urlsplit(base).hostname in {"127.0.0.1", "localhost"}
          and re.fullmatch(r"(?:pos|ospos)[a-z0-9_]*(?:acceptance|test)[a-z0-9_]*", schema)
          and re.fullmatch(r"[a-zA-Z0-9_]+", prefix) and db("SELECT DATABASE()") == [[schema]],
          "isolation: exact loopback acceptance database")
    check(db("SELECT COUNT(*) FROM T_sales") == [["5"]]
          and db("SELECT COUNT(*) FROM T_customer_receivable_due_changes") == [["0"]],
          "pristine phase 2 fixture")
    fixture = Path(__file__).with_name("pos-10-fixture.sh")
    post("login", {"username": os.environ.get("POS_TEST_USERNAME", "admin"),
                   "password": os.environ.get("POS_TEST_PASSWORD", "pointofsale")}, request("login"))
    cust = int(db("SELECT person_id FROM T_customers WHERE deleted=0")[0][0])
    today = dt.datetime.now(ZoneInfo("Asia/Aden")).date()
    report = lambda params="": json.loads(request(f"customers/receivables?format=json{params}"))
    check(report()["today"] == today.isoformat(), "local shop date")
    row = report()["rows"][0]
    check((row["outstanding"], row["undated"], row["overdue"], row["open_invoices"]) == ("400.00", "400.00", "0.00", "1"),
          "returned 200 against 600; settled invoice excluded; no inferred overdue date", row)
    check("المدينون والمتأخرات" in request("customers") and "المدينون والمتأخرات" in request("customers/receivables"),
          "Arabic customers menu opens the aging view")
    page = request("customers/receivableDueDate/2")
    expect_status(422, lambda: post("customers/receivableDueDate/2",
                                   {"expected_due_date": "", "due_date": "2026-02-30", "reason": "fixture"}, page))
    post("customers/receivableDueDate/2", {"expected_due_date": "", "due_date": today.isoformat(), "reason": "fixture"}, page)
    expect_status(409, lambda: post("customers/receivableDueDate/2",
                                   {"expected_due_date": "", "due_date": today.isoformat(), "reason": "stale"}, request("customers/receivableDueDate/2")))
    check(db("SELECT sale_id, employee_id, previous_due_date, new_due_date, reason FROM T_customer_receivable_due_changes") ==
          [["2", "1", "NULL", today.isoformat(), "fixture"]], "audit stores server actor, prior and new dates, reason; stale edit adds nothing")
    check(report()["rows"][0]["today"] == "400.00" and report()["overdue"] == "0.00", "due today is not overdue")
    expect_status(422, lambda: post("customers/receivableDueDate/2",
                                   {"expected_due_date": today.isoformat(), "due_date": "", "reason": " "}, request("customers/receivableDueDate/2")))
    post("customers/receivableDueDate/2", {"expected_due_date": today.isoformat(), "due_date": "", "reason": "clear date"}, request("customers/receivableDueDate/2"))
    check(report()["rows"][0]["undated"] == "400.00", "cleared date returns to undated")
    subprocess.run(["bash", fixture, "deny-edit"], check=True)
    try:
        check("due_date_reason" not in request("customers/receivableDueDate/2"), "read-only employee has no date form")
        expect_status(403, lambda: post("customers/receivableDueDate/2",
                                       {"expected_due_date": "", "due_date": today.isoformat(), "reason": "not authorized"}, request("customers/receivableDueDate/2")))
    finally:
        subprocess.run(["bash", fixture, "allow-edit"], check=True)
    subprocess.run(["bash", fixture, "deny-read"], check=True)
    try:
        expect_status(403, lambda: request("customers/receivables?format=json"))
    finally:
        subprocess.run(["bash", fixture, "allow-read"], check=True)

    other = json_ok(post("customers/save", {"first_name": "TEST-P10", "last_name": "Second",
                      "email": "", "phone_number": "777000010", "address_1": "", "address_2": "",
                      "city": "", "state": "", "zip": "", "country": "", "comments": "", "tax_id": "",
                      "account_number": "", "company_name": "", "discount": "", "package_id": "",
                      "sales_tax_code_id": "", "date": dt.datetime.now(ZoneInfo("Asia/Aden")).strftime("%Y-%m-%d %H:%M:%S"), "employee_id": 1}, request("customers")),
                    "second synthetic customer")
    other_id = int(other["id"])
    barcode = "2000000000015"

    def create_sale(owner, number, due="", reject=None):
        p = post("sales/changeMode", {"mode": "sale_invoice"}, request("sales"))
        p = post("sales/selectCustomer", {"customer": owner}, p)
        p = post("sales/add", {"item": barcode}, p)
        check(f'name="receivable_due_date"' in p, "optional due date in real unpaid invoice form")
        post("sales/setInvoiceNumber", {"sales_invoice_number": str(number)}, p)
        if reject:
            previous = sales_count()
            rejected = post("sales/complete", {"receivable_due_date": reject}, request("sales"))
            check("تاريخ استحقاق صالحًا" in rejected and sales_count() == previous, "invalid initial date refuses any sale write")
        post("sales/complete", {"receivable_due_date": due}, request("sales"))
        sale_id = int(db(f"SELECT sale_id FROM T_sales WHERE invoice_number='{number}'")[0][0])
        return sale_id

    upcoming = (today + dt.timedelta(days=7)).isoformat()
    future_id = create_sale(cust, 91000, upcoming, "2026-02-30")
    check(db(f"SELECT due_date FROM T_customer_receivables WHERE sale_id={future_id}") == [[upcoming]],
          "due date saved with invoice atomically")
    for i, age in enumerate((1, 30, 31, 60, 61, 90, 91)):
        sale_id = create_sale(other_id, 91001 + i)
        subprocess.run(["bash", fixture, "backdate-opened", str(sale_id)], check=True)
        due = (today - dt.timedelta(days=age)).isoformat()
        p = request(f"customers/receivableDueDate/{sale_id}")
        post(f"customers/receivableDueDate/{sale_id}", {"expected_due_date": "", "due_date": due, "reason": "aging fixture"}, p)

    view = report("&sort=overdue")
    check([int(r["customer_id"]) for r in view["rows"]] == [other_id, cust], "order by overdue")
    other_row, first_row = view["rows"]
    check([other_row[k] for k in ["days_1_30", "days_31_60", "days_61_90", "days_91_plus"]] ==
          ["400.00", "400.00", "400.00", "200.00"], "agings at 1/30/31/60/61/90/91 day boundaries")
    check(other_row["earliest_due"] == (today - dt.timedelta(days=91)).isoformat()
          and first_row["future"] == "200.00" and view["outstanding"] == "2000.00" and view["overdue"] == "1400.00",
          "earliest open date and exact portfolio totals")
    check(report("&filter=overdue")["count"] == 1 and report("&filter=undated")["count"] == 1
          and report("&q=777000010")["overdue"] == "1400.00" and report("&q=%25")["count"] == 0
          and report("&page=2")["rows"] == [], "filters, literal search, phone search, and page bounds")

    target = next(int(r[0]) for r in db("SELECT sale_id FROM T_sales WHERE invoice_number=91001"))
    for amt in (50, 25):
        p = request(f"collections/collect/{target}")
        key = re.search(r'name="request_key" value="([^"]+)"', p).group(1)
        post(f"collections/collect/{target}", {"amount": amt, "request_key": key}, p)
    check(report()["overdue"] == "1325.00", "two separate receipts reduce overdue once each")
    p = request(f"collections/collect/{target}")
    key = re.search(r'name="request_key" value="([^"]+)"', p).group(1)
    post(f"collections/collect/{target}", {"amount": "125", "request_key": key}, p)
    after = report()
    check(after["overdue"] == "1200.00" and int(after["rows"][0]["open_invoices"]) == 6, "settled invoice leaves aging")
    for r in after["rows"]:
        statement = json.loads(request(f"customers/statement/{r['customer_id']}?format=json"))
        buckets = sum(Decimal(r[k]) for k in ["future", "today", "days_1_30", "days_31_60", "days_61_90", "days_91_plus", "undated"])
        check(Decimal(statement["outstanding"]) == Decimal(r["outstanding"]) == buckets,
              "customer statement, aging buckets and listing balance agree")
    check(db("SELECT COUNT(*) FROM T_sales") == [["13"]], "date changes and cash collections did not create sales")


if __name__ == "__main__":
    go()
