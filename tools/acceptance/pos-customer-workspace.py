#!/usr/bin/env python3
"""POS-39/40 workspace acceptance on a dedicated phase-2 snapshot only."""
from pathlib import Path
from runpy import run_path
from urllib.error import HTTPError
from urllib.parse import urlencode
from statistics import median
from time import perf_counter

helper = Path(__file__).with_name("pos-phase1.py")
globals().update({k:v for k,v in run_path(str(helper)).items() if not k.startswith("__")})
failures = []

def expect(condition, label, observed=None):
    print(f"{'PASS' if condition else 'FAIL'} {label}" + (f" | {observed!r}" if observed is not None else ""), flush=True)
    if not condition:
        failures.append(label)

def write(sql):
    return subprocess.check_output([os.environ["POS_WORKSPACE_FIXTURE_CLI"], "-NBe", sql.replace("T_", prefix)], text=True)

def status(path):
    try:
        return 200, request(path)
    except HTTPError as err:
        return err.code, err.read().decode()

def access(path):
    try:
        with http.open(base + "/" + path, timeout=10) as r:
            return r.code, urlsplit(r.url).path
    except HTTPError as e:
        return e.code, urlsplit(e.url).path

def denied(r):
    return r[0] in (401,403) or r[1].startswith(('/no_access','/login'))

def login(name):
    cookie.clear()
    csrf_token.clear()
    page = request("login")
    post("login", {"username":name, "password":os.environ.get("POS_TEST_PASSWORD","pointofsale")},page)
    assert access("home") == (200,"/home"), f"login failed for {name}"

def lookup(resource, term, n=25, offset=0):
    return json.loads(request(resource+"/search?"+urlencode(dict(search=term, limit=n, offset=offset, sort="people.person_id", order="asc"))))

def register(resource, form, data, record_id=None):
    url = resource+"/view"+(f"/{record_id}" if record_id else "")
    page = request(url)
    fields = fdata(page, form)
    fields.update(data)
    return json.loads(post(resource+"/save"+(f"/{record_id}" if record_id else ""), fields, page))

def main():
    if (urlsplit(base).scheme != "http" or urlsplit(base).hostname not in ("127.0.0.1", "localhost")
            or not re.fullmatch(r"pos40_workspace_[0-9]+_test", schema)
            or not re.fullmatch(r"[a-zA-Z0-9_]+", prefix)
            or write("SELECT DATABASE()").strip() != schema or db("SELECT DATABASE()") != [[schema]]):
        raise SystemExit("refusing non-disposable or non-loopback test configuration")
    cid = int(db("SELECT person_id FROM T_people WHERE UPPER(first_name)='TEST-P1'")[0][0])
    if (db(f"SELECT COUNT(*) FROM T_customer_receivables WHERE customer_id={cid}") != [["2"]]
            or db("SELECT COUNT(*) FROM T_sales") != [["5"]]
            or db("SELECT COUNT(*) FROM T_people WHERE first_name LIKE 'QAW40%'") != [["0"]]):
        raise SystemExit("restore the pristine synthetic Phase 2 fixture before rerunning")
    print("PASS loopback / exact disposable schema / phase 2 fixture",flush=True)

    activity=f"customers/activity/{cid}"
    stmt=f"customers/statement/{cid}"
    print_url=f"customers/statementPrint/{cid}"
    for path in (activity,stmt+"?format=json",print_url):
        expect(denied(access(path)), "anonymous financial entry denied: "+path)

    login(os.environ.get("POS_TEST_USERNAME","admin"))
    customer = register("customers","customer_form",{"first_name":"عميل قبول","last_name":"QAW40Customer","email":"qaw40@example.test","phone_number":"700004040","account_number":"QAW40-ACCT","company_name":"QAW40Company"})
    assert customer["success"] is True,customer
    customer_id = int(customer["id"])
    supplier = register("suppliers","supplier_form",{"first_name":"مورد قبول","last_name":"QAW40Supplier","company_name":"QAW40Vendor","email":"qaw40supplier@example.test","phone_number":"700004041"})
    assert supplier["success"] is True,supplier
    supplier_id = int(supplier["id"])
    expect(db(f"SELECT (SELECT COUNT(*) FROM T_customers WHERE person_id={supplier_id}),(SELECT COUNT(*) FROM T_suppliers WHERE person_id={customer_id})")==[["0","0"]],"normal creates preserve customer/supplier separation")
    expect(register("customers","customer_form",{"phone_number":"700004042"},customer_id)["success"],"edit customer through rendered form")
    expect(register("suppliers","supplier_form",{"company_name":"QAW40Vendor Revised"},supplier_id)["success"],"edit supplier through rendered form")
    for term in ("عميل قبول","QAW40-ACCT","QAW40Company","700004042","qaw40@example.test"):
        result=lookup("customers",term)
        expect(result["total"]==1 and str(result["rows"][0]["people.person_id"])==str(customer_id),"customer search: "+term)
    expect(lookup("suppliers","QAW40Vendor Revised")["total"]==1,"supplier company search")
    expect(lookup("customers","QAW40-missing")["total"]==0,"empty search result")

    sales_day=db(f"SELECT DATE(MIN(sale_time)) FROM T_sales WHERE customer_id={cid}")[0][0]
    for key, value in [
        ("from","2026-02-30"),("page","0"),("type","unknown"),
        ("kind","unknown"),("from","2099-01-01&to=2098-01-01")
    ]:
        st,_=status(f"{activity}?{key}={value}")
        expect(st==400,"activity rejects invalid "+key,st)
    expect(status(activity+"?page=1")[0]==200 and status(activity)[0]==200,"default and first activity page remain valid")
    expect(status(activity+"?from="+sales_day+"&to="+sales_day)[0]==200,"activity inclusive day renders")
    expect(status(activity+"?search=81202&type=credit")[0]==200,"filter by credit and invoice reference renders")
    expect(status("customers/profile/19999999")[0]==404 and status("customers/activity/19999999")[0]==404,"nonexistent profile/activity IDs")
    ledger = lambda: db("CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_collection_receipts,T_customer_return_credits,T_inventory,T_item_quantities")
    before = ledger()

    for bad_date in ("32/02/2026", "2026-02-30 09:00:00", ""):
        page = request(f"customers/view/{customer_id}")
        fields = fdata(page, "customer_form")
        fields.update({"date":bad_date, "phone_number":"700004043"})
        try:
            reply = json.loads(post(f"customers/save/{customer_id}", fields, page))
            expect(reply.get("success") is False and reply.get("field") == "date" and bool(reply.get("message")),
                   "invalid customer date has localized field feedback", bad_date)
        except (HTTPError, ValueError) as e:
            expect(False,"invalid customer date has localized field feedback",str(e))
    expect(lookup("customers","700004042")["total"]==1,"invalid save did not change contact")

    role_map={"customer":"customers","report":"customers reports reports_sales","collect":"sales sales_stock reports reports_sales","cashier":"sales sales_stock","supplier":"suppliers"}
    for n,(role,grants) in enumerate(role_map.items(),91000):
        write(f"""INSERT INTO T_people SELECT 'QAW40Staff','{role}',gender,phone_number,email,address_1,address_2,city,state,zip,country,comments,{n} FROM T_people WHERE person_id=1;
INSERT INTO T_employees (username,password,person_id,deleted,hash_version,language,language_code) SELECT 'qaw40{role}',password,{n},0,hash_version,language,language_code FROM T_employees WHERE person_id=1;
INSERT INTO T_grants (permission_id,person_id,menu_group) SELECT permission_id,{n},menu_group FROM T_grants WHERE person_id=1 AND permission_id IN ({','.join(repr(g) for g in (grants+" home").split())});""")
    login("qaw40customer")
    result=lookup("customers","TEST-P1")
    expect(result["total"]==1 and access(f"customers/profile/{cid}")== (200,f"/customers/profile/{cid}"),"customers-only account can open contact profile")
    expect(all(denied(access(path)) for path in [activity, stmt+"?format=json", print_url, "collections/collect/2"]), "customers-only account denied financial/detail/collection")
    row = result["rows"][0]
    expect("total" not in row and "total" not in json.loads(request(f"customers/row/{cid}")),
           "customers-only list and row contain no outstanding balance")
    expect("customer_stats_info" not in request(f"customers/view/{cid}"),
           "customers-only edit form omits historical purchase statistics")
    login("qaw40report")
    expect(all(access(path)[0]==200 and not denied(access(path)) for path in [activity,stmt+"?format=json",print_url]),"reports grant allows customer financial read and print")
    customer_page = lookup("customers","TEST-P1")["rows"][0]
    customer_row = json.loads(request(f"customers/row/{cid}"))
    view = request(f"customers/view/{cid}")
    stats_value = re.search(r'name="total"[^>]*value="([^"]+)"', view)
    outstanding = json.loads(request(stmt+"?format=json"))["outstanding"]
    expect(customer_page["total"] == customer_row["total"] and bool(stats_value)
           and money(customer_row["total"]) == Decimal(outstanding),
           "authorized directory and row match the receivables statement; separate purchase statistics remain visible")
    expect(denied(access("collections/collect/2")),"read-only reports account cannot open collection")
    login("qaw40cashier")
    expect(access("sales")== (200,"/sales") and denied(access("collections/collect/2")), "cashier can sell but cannot collect without financial grant")
    cashier_page = post("sales/selectCustomer", {"customer":cid}, request("sales"))
    expect("remove_customer_button" in cashier_page and "data-customer-purchase-total" not in cashier_page,
           "cashier customer selection keeps the register available without historical spend")
    login("qaw40collect")
    cashier_page = post("sales/selectCustomer", {"customer":cid}, request("sales"))
    expect("remove_customer_button" in cashier_page and "data-customer-purchase-total" in cashier_page,
           "cashier with reports permission retains the historical spend row")
    opened=access("collections/collect/2")
    expect(opened== (200,"/collections/collect/2"),"cashier with financial grant can open collection",opened)
    expect(denied(access(f"customers/view/{cid}")),"cashier without customer-module grant cannot edit contacts")
    login("qaw40supplier")
    expect(lookup("suppliers","QAW40Vendor Revised")["total"]==1 and denied(access(stmt+"?format=json")), "suppliers-only account isolated from customer balances")
    expect(ledger()==before,"workspace and permission checks leave ledgers and stock unchanged")

    login(os.environ.get("POS_TEST_USERNAME","admin"))
    write("""INSERT INTO T_people SELECT CONCAT('QAW40Scale', LPAD(seq,4,'0')), 'Fixture', NULL, '', '', '', '', '', '', '', '', '', 100000+seq FROM seq_1_to_2000;
INSERT INTO T_customers(person_id,employee_id) SELECT person_id,1 FROM T_people WHERE person_id BETWEEN 100001 AND 102000;""")
    def selects():
        return int(write("SHOW GLOBAL STATUS LIKE 'Com_select'").split()[1])
    stats={}
    for count in (10,25,100):
        ms=[]; queries=[]
        for _ in range(5):
            q=selects()
            start=perf_counter()
            data=lookup("customers","QAW40Scale",count)
            ms.append((perf_counter()-start)*1000)
            queries.append(selects()-q)
            assert data["total"]==2000 and len(data["rows"])==count
        stats[count]=(round(median(ms),1),int(median(queries)))
        print(f"MEASURE total=2000 page={count} median_ms={stats[count][0]} median_selects={stats[count][1]}",flush=True)
    expect(stats[100][1]-stats[10][1]<=2, "search select count does not grow one per returned row",stats)
    expect([r["people.person_id"] for r in lookup("customers","QAW40Scale",10,10)["rows"]] != [r["people.person_id"] for r in lookup("customers","QAW40Scale",10)["rows"]],"search pagination returns a distinct page")
    print(f"RESULT failures={len(failures)}",flush=True)
    return bool(failures)

if __name__=="__main__":
    raise SystemExit(main())
