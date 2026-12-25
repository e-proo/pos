#!/usr/bin/env python3
"""Pure planner scenarios plus real temporary git rename/base checks."""
import importlib.util
from pathlib import Path
import subprocess
import tempfile
import os

spec = importlib.util.spec_from_file_location("impact", Path(__file__).with_name("pos-ci-impact.py"))
m = importlib.util.module_from_spec(spec)
spec.loader.exec_module(m)

def test(paths, *, full=False, includes=(), excludes=(), **kwargs):
    result = m.classify(paths, **kwargs)
    assert result["mode"] == "shadow-advisory" and not result["release_authorized"] and not result["reuse_authorized"]
    assert result["full_required"] is full, result
    assert set(includes) <= set(result["required_groups"]), result
    assert not set(excludes) & set(result["required_groups"]), result
    if full:
        assert set(result["required_groups"]) == m.FULL
    return result

test(["docs/POS-57-TEST-STRATEGY.md"], includes=["fast"], excludes=["native-runtime", "database-matrix"])
test(["public/css/pos-mobile-customers.css"], includes=["ui", "sales-cash-customers"], excludes=["native-runtime"])
test(["app/Views/customers/profile.php"], includes=["sales-cash-customers", "print-export"], excludes=["native-runtime"])
test(["app/Controllers/Sales.php"], includes=["database-matrix", "security", "sales-cash-customers", "purchase-fx-inventory"])
test(["app/Controllers/Items.php"], includes=["sales-cash-customers", "purchase-fx-inventory", "database-matrix"])
test(["app/Views/partial/header.php"], includes=["security", "ui", "purchase-fx-inventory"])
test(["app/Language/ar-EG/Sales.php"], includes=["print-export", "ui"], excludes=["native-runtime"])
test(["tools/acceptance/pos56-financial-rehearsal.py"], includes=["native-schema-finance", "sales-cash-customers"], excludes=["native-runtime"])
test(["tools/acceptance/pos-native-schema-focused-gateway.mjs"], includes=["native-schema-finance"], excludes=["native-runtime"])
test(["tools/deployment/PosManagerPublisherReview.php"], includes=["manager-review", "security", "gateway"], excludes=["native-runtime"])
test(["update-gateway/provider-staging.mjs"], includes=["gateway", "security"], excludes=["native-runtime"])
test(["tools/acceptance/windows/Measure-PosFieldHost.ps1"], includes=["field-evidence"], excludes=["native-runtime"])
test(["app/Database/Migrations/20261225020000_Example.php"], full=True)
test(["tools/deployment/windows/PosNative.psm1"], full=True)
test(["app/Filters/CsrfFilter.php"], full=True)
test(["app/Config/Routes.php"], full=True)
test(["composer.lock"], full=True)
test(["update-gateway/package-lock.json"], full=True)
test([".github/workflows/pos-native-windows-integration.yml"], full=True)
test(["tools/acceptance/pos-release-candidate.json"], full=True)
test(["docs/POS-56-ACCEPTANCE-MATRIX.json"], full=True)
test(["app/Views/customers/profile.php", "unknown.php"], full=True)
test(["../app/Views/customers/profile.php"], full=True)
test([None], full=True)
test(["public/css/pos.css\nmalicious"], full=True)
test(["public/css/pos.css"], full=True, release=True)
test([], full=True, uncertain="no base")
test(["app/Views/customers/profile.php", "update-gateway/provider-staging.mjs"], includes=["sales-cash-customers", "gateway"], excludes=["native-runtime"])
assert m.from_git("HEAD", "HEAD")["full_required"]
cwd = os.getcwd()
with tempfile.TemporaryDirectory(prefix="pos-impact-") as tmp:
    os.chdir(tmp)
    try:
        def g(*args):
            return subprocess.check_output(["git", *args], stderr=subprocess.DEVNULL).decode().strip()
        g("init"); g("config","user.email","fixture@example.invalid");g("config","user.name","fixture")
        Path("public/css").mkdir(parents=True);Path("public/css/old.css").write_text("x")
        g("add",".");g("commit","-m","base");base=g("rev-parse","HEAD")
        Path("public/css/old.css").rename("public/css/new.css")
        g("add","-A");g("commit","-m","rename");head=g("rev-parse","HEAD")
        result=m.from_git(base,head)
        assert not result["full_required"] and {a["path"] for a in result["changes"]}=={"public/css/old.css","public/css/new.css"}
        assert m.from_git(head,base)["full_required"]
        g("checkout",base);Path("public/css/old.css").unlink();Path("app").mkdir();Path("app/unknown.php").write_text("x")
        g("add","-A");g("commit","-m","unknown rename");other=g("rev-parse","HEAD")
        assert m.from_git(base,other)["full_required"]
        assert m.from_git(other,head)["full_required"]
        g("checkout",head);Path("public/css/new.css").chmod(0o755)
        g("add","-A");g("commit","-m","mode change");mode=g("rev-parse","HEAD")
        assert m.from_git(head,mode)["full_required"]
        Path("public/css/link.css").symlink_to("new.css")
        g("add","-A");g("commit","-m","symlink");link=g("rev-parse","HEAD")
        assert m.from_git(mode,link)["full_required"]
    finally:
        os.chdir(cwd)
print("PASS 29 policy scenarios and actual temporary git rename/ancestry/mode/symlink cases; shadow only, no release or reuse authorization")

# GitHub can treat a skipped conditional job as a passing required check.
# A stable decision gate must reject all incomplete or mismatched evidence.
commit = "a" * 40
required = ["fast", "native-schema-finance"]
good = [{"group": group, "head_sha": commit, "event": "pull_request",
         "status": "completed", "conclusion": "success", "run_id": 12, "job_id": index}
        for index, group in enumerate(required, 1)]
verify = lambda rows: m.verify_required_suite_inventory(required, rows, commit, "pull_request")
assert verify(good)
assert not verify(good[:1])
assert not verify(good + [good[0]])
for changes in [
    {"conclusion": "skipped"}, {"conclusion": "cancelled"}, {"conclusion": "neutral"},
    {"status": "in_progress"}, {"conclusion": None}, {"head_sha": "b" * 40},
    {"event": "workflow_dispatch"}, {"run_id": 0}, {"job_id": True},
]:
    assert not verify([good[0], good[1] | changes]), changes
assert not m.verify_required_suite_inventory([], [], commit, "pull_request")
print("PASS 13 stable decision inventory cases: skipped/cancelled/missing/manual or wrong commit cannot satisfy required suite")
