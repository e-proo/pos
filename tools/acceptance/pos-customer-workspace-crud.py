#!/usr/bin/env python3
"""Supplemental POS-40 normal/denied actions on synthetic local data only."""
from pathlib import Path
from runpy import run_path
import os

if not __debug__:
    raise SystemExit("refusing to run fixture checks with Python assertions disabled")

workspace = run_path(str(Path(__file__).with_name("pos-customer-workspace.py")))
globals().update({k: v for k, v in workspace.items() if not k.startswith("__")})
assert urlsplit(base).scheme == "http" and urlsplit(base).hostname in ("localhost", "127.0.0.1")
assert re.fullmatch(r"pos40_workspace_[0-9]+_test", schema)
assert re.fullmatch(r"[A-Za-z0-9_]+",prefix)
assert write("SELECT DATABASE()").strip() == schema and db("SELECT DATABASE()") == [[schema]]
assert db("SELECT COUNT(*) FROM T_people WHERE first_name IN ('POSQAExtra','POSQARejected')") == [["0"]]
assert db("SELECT COUNT(*) FROM T_employees WHERE username IN ('qaw40customer','qaw40supplier','qaw40cashier')") == [["3"]]

ledger = lambda: db("CHECKSUM TABLE T_sales,T_sales_payments,T_customer_receivables,T_customer_collection_receipts,T_inventory,T_item_quantities")
before = ledger()

def mutate_status(route, fields, page):
    try:
        body = post(route, fields, page)
        try:
            return json.loads(body).get("success") is True
        except (ValueError, AttributeError):
            return False
    except HTTPError as err:
        assert err.code in (401,403), (route, err.code)
        return False

login("qaw40customer")
customer = register("customers", "customer_form", {"first_name":"POSQAExtra","last_name":"Customer","phone_number":"700004067"})
assert customer.get("success") is True,customer
cid = int(customer["id"])
expect(register("customers", "customer_form", {"phone_number":"700004068"}, cid).get("success") is True and lookup("customers","700004068")["total"] == 1,"contact-role creates, edits, and finds a customer")

# Reuse complete, valid fields from the allowed role to avoid mistaking a
# validation error (such as a missing date) for a permission denial.
valid_edit = {
    k: v for k, v in fdata(request(f"customers/view/{cid}"), "customer_form").items()
    if "csrf" not in k.lower()
}
valid_edit["first_name"] = "POSQARejected"
valid_new = {
    k: v for k, v in fdata(request("customers/view"), "customer_form").items()
    if "csrf" not in k.lower()
}
valid_new.update(first_name="POSQARejected", last_name="DeniedWrite")

login("qaw40supplier")
supplier = register("suppliers","supplier_form",{"first_name":"POSQAExtra","last_name":"Supplier","company_name":"POSQAExtra Supplier"})
assert supplier.get("success") is True,supplier
sid = int(supplier["id"])
page = request("suppliers")
expect(not mutate_status(f"customers/save/{cid}",valid_edit,page),"supplier-role cannot edit a customer")
expect(not mutate_status("customers/delete",{"ids[]":[cid]},page),"supplier-role cannot delete a customer")

login("qaw40cashier")
page = request("sales")
expect(not mutate_status("customers/save",valid_new,page),"sale-only role cannot create a customer")
expect(not mutate_status("customers/delete",{"ids[]":[cid]},page),"sale-only role cannot delete a customer")

login("qaw40customer")
expect(lookup("customers","700004068")["total"]==1 and db(f"SELECT first_name FROM T_people WHERE person_id={cid}")==[["POSQAExtra"]] and db("SELECT COUNT(*) FROM T_people WHERE first_name='POSQARejected'")==[["0"]],"denied writes leave the fixture unchanged")
expect(mutate_status("customers/delete", {"ids[]":[cid]}, request("customers")),"contact-role removes contact with no history")
expect(lookup("customers","700004068")["total"]==0 and db(f"SELECT deleted FROM T_customers WHERE person_id={cid}")==[["1"]],"deleted contact disappears from search and keeps a soft-delete row")

login("qaw40supplier")
expect(mutate_status("suppliers/delete", {"ids[]":[sid]}, request("suppliers")),"supplier-role removes isolated supplier")
expect(lookup("suppliers","POSQAExtra Supplier")["total"]==0 and db(f"SELECT deleted FROM T_suppliers WHERE person_id={sid}")==[["1"]],"supplier is hidden without changing customer records")
expect(ledger()==before,"CRUD checks leave all financial and stock tables unchanged")
raise SystemExit(bool(failures))
