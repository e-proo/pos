"""Disposable Windows POS-55: actual sale and cash reconciliation before/after runtime-only upgrade."""
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time
import hashlib
from urllib.parse import urlsplit
from decimal import Decimal

root = Path(os.environ["POS55_FIXTURE_ROOT"])
assert os.environ.get("GITHUB_ACTIONS") == "true" and os.name == "nt"
assert str(root) == "C:\\POSLabMgr" + os.environ["GITHUB_RUN_ID"]
state = json.loads((root / "control" / "installed.json").read_text(encoding="utf-8"))
database = state["database"]
url = state["url"]
assert urlsplit(url).hostname == "127.0.0.1" and urlsplit(url).port == 18091
assert re.fullmatch(r"pos_(?:initial|candidate)_[a-f0-9]{12}", database)
assert state["sequence"] == 2
mode = sys.argv[1]
assert mode in ("before", "after", "apache-after", "engine-after")
expected = {"before": 0, "after": 1, "apache-after": 2, "engine-after": 3}[mode]
os.environ["POS_URL"] = url
spec = importlib.util.spec_from_file_location("phase1", Path(__file__).with_name("pos-phase1.py"))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)

def db(q):
    assert q.lstrip().upper().startswith("SELECT ")
    command = [str(root / "runtime" / "mariadb" / "bin" / "mariadb.exe"),
               "--defaults-file=" + str(root / "config" / "admin" / "root-client.ini"),
               "--database=" + database, "--batch", "--skip-column-names",
               "--execute=" + q.replace("T_", "ospos_")]
    return [line.split("\t") for line in subprocess.check_output(command, encoding="utf-8").splitlines()]
h.db = db
assert db("SELECT COUNT(*) FROM T_sales") == [[str(expected)]]
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
loc = db("SELECT location_id FROM T_stock_locations WHERE deleted=0")[0][0]
auth = h.post("login", {"username":"admin", "password":"Fixture-Admin-Only-2026!"}, h.request("login"))
assert 'id="login-form"' not in auth
def drawer_act(action, fields):
    return h.post("cash_drawers/" + action, fields, h.request("cash_drawers"))
barcode = "2000000000053"
if mode == "before":
    assert db("SELECT COUNT(*) FROM T_pos_cash_drawers") == [["0"]]
    drawer_act("configure", {"name":"POS55 fixture drawer", "employee_id":1, "sale_default":"1"})
    h.json_ok(h.post("items/save", {"name":"POS55 Fixture milk","category":"Fixture","item_number":barcode,
               "description":"","tax_names[]":[""],"tax_percents[]":[""],"receiving_quantity":1,"qty_per_pack":1,
               "unit_price":200,"cost_price":150,"reorder_level":0,"pack_name":"piece",f"quantity_{loc}":5}, h.request("items")),
               "runtime fixture item")
drawer = db("SELECT id FROM T_pos_cash_drawers")[0][0]
drawer_act("open", {"drawer_id":drawer,"opening_cash":"0"})
page = h.post("sales/add", {"item":barcode}, h.request("sales"))
form = h.fdata(page, "buttons_form")
form.update({"checkout_amount":"200","checkout_method":"cash","checkout_intent":"pay"})
# In the first rehearsal the same real sale runs while the online backup
# holds its media lease. The cash shift remains open for manual + SYSTEM
# scheduled backups; the existing runtime acceptance totals are unchanged.
backup_process = None
if mode == "before":
    powershell = str(Path(os.environ["SystemRoot"]) / "System32/WindowsPowerShell/v1.0/powershell.exe")
    launcher = str(root / "bootstrap/windows/Invoke-PosMaintenance.ps1")
    service_names = [state["apache_service"], state["mariadb_service"]]

    def service_pids():
        command = "Get-CimInstance Win32_Service|Where-Object {$_.Name -in @(" + ",".join("'" + n + "'" for n in service_names) + ")}|Sort-Object Name|Select-Object Name,ProcessId|ConvertTo-Json -Compress"
        return json.loads(subprocess.check_output([powershell, "-NoProfile", "-NonInteractive", "-Command", command], encoding="utf-8"))

    before_pids = service_pids()
    backup_process = subprocess.Popen([powershell, "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "RemoteSigned", "-File", launcher,
                                       "-InstallRoot", str(root), "-Action", "Backup", "-ConfirmMaintenance"],
                                      stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, encoding="utf-8")
    lease = "epro_pos_media_v1_" + hashlib.md5(database.encode("ascii")).hexdigest()
    try:
        for _ in range(300):
            if db("SELECT IS_USED_LOCK('" + lease + "')")[0][0] != "NULL":
                break
            assert backup_process.poll() is None, "Backup ended before obtaining live lease."
            time.sleep(.05)
        else:
            raise AssertionError("No online media lease observed.")
        assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["1"]]
        h.post("sales/complete", form, page)
        out, err = backup_process.communicate(timeout=600)
        assert backup_process.returncode == 0 and (receipt := json.loads(out[out.index("{"):]))["state"] == "online_backup_verified", err
        assert receipt["integrity_verified"] and not receipt["sales_interrupted"]
        assert service_pids() == before_pids, "Manual online backup changed service PID."
        assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["1"]]
        # Actual enrolled SYSTEM task uses the same fixed manager and writes
        # a separate receipt, not a previously created manual backup.
        previous = json.loads((root / "control/last-backup.json").read_text(encoding="utf-8"))["sha256"]
        task = state["apache_service"] + "-FullBackup"
        subprocess.check_call([powershell, "-NoProfile", "-NonInteractive", "-Command", "Start-ScheduledTask -TaskName '" + task + "' -TaskPath '\\'"])
        for _ in range(300):
            time.sleep(.5)
            task_state = subprocess.check_output([powershell, "-NoProfile", "-NonInteractive", "-Command",
                "(Get-ScheduledTask -TaskName '" + task + "').State"], encoding="utf-8").strip()
            if task_state != "Ready":
                continue
            latest = json.loads((root / "control/last-backup.json").read_text(encoding="utf-8"))
            if latest["sha256"] == previous:
                continue
            scheduled = json.loads((root / "control/last-scheduled-backup.json").read_text(encoding="utf-8"))
            if scheduled["state"] == "verified" and scheduled["completed_utc"] >= latest["created_utc"]:
                break
        else:
            raise AssertionError("Scheduled open-shift backup not verified.")
        assert latest["scope"] == "full_transactional_online" and service_pids() == before_pids
        assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["1"]]
        print("PASS real POS sale while manual online backup active, scheduled SYSTEM backup with open shift, unchanged service PIDs.")
    finally:
        if backup_process.poll() is None:
            backup_process.kill()
            backup_process.communicate()
else:
    h.post("sales/complete", form, page)
assert db("SELECT COUNT(*) FROM T_sales") == [[str(expected + 1)]]
assert Decimal(db("SELECT SUM(payment_amount-cash_refund) FROM T_sales_payments")[0][0]) == Decimal(200 * (expected + 1))
assert Decimal(db("SELECT q.quantity FROM T_items i JOIN T_item_quantities q USING(item_id) WHERE i.item_number='"+barcode+"'")[0][0]) == Decimal(4 - expected)
sid, version = db("SELECT id,version FROM T_pos_cash_shifts WHERE closed_at IS NULL")[0]
assert Decimal(db("SELECT SUM(amount) FROM T_pos_cash_movements WHERE shift_id="+sid+" AND channel='cash'")[0][0]) == Decimal("200")
drawer_act("close", {"shift_id":sid,"version":version,"counted_cash":"200","counted_bank":"0","counted_check":"0"})
assert db("SELECT COUNT(*) FROM T_pos_cash_shifts WHERE closed_at IS NULL") == [["0"]]
print(f"PASS actual runtime {mode} sale, {expected+1} sales, {200*(expected+1)} cash, stock {4-expected}, closed shift reconciled.")
