#!/usr/bin/env python3
"""POS-57 shadow impact planner. Advice only; never authorizes a release or skips CI."""
import argparse
import json
import re
import subprocess

GROUPS = (
    "fast", "ui", "sales-cash-customers", "purchase-fx-inventory",
    "print-export", "security", "database-matrix", "gateway",
    "native-schema-finance", "native-runtime", "manager-review",
    "field-evidence", "full-acceptance",
)
FULL = set(GROUPS)
RULES = (
    # Specific acceptance fixtures precede the broad unknown-test rule.
    (r"tools/acceptance/(?:pos56-financial-rehearsal(?:-local)?\.py|pos-native-schema-acceptance\.ps1|pos-native-schema-console-test\.py|pos-native-schema-focused(?:-publisher|-gateway)?\.(?:ps1|php|mjs))", {"fast", "native-schema-finance", "sales-cash-customers", "purchase-fx-inventory", "print-export"}),
    (r"tools/(?:deployment/(?:PosManagerBaseReview|PosManagerPublisherReview|PosManagerCandidateLab|pos-manager-base-review)\.php|acceptance/(?:pos-manager-base-review|pos-manager-publisher-review|pos-manager-candidate-lab-build|pos-native-manager-candidate-input)\.php|acceptance/(?:PosManagerCandidateReview\.psm1|pos-native-manager-candidate\.ps1|pos-manager-candidate-review-test\.ps1))", {"fast", "manager-review", "gateway", "security"}),
    (r"tools/acceptance/(?:pos56-field-evidence(?:-test)?\.php|windows/Measure-PosFieldHost\.ps1)", {"fast", "field-evidence"}),
    (r"update-gateway/(?:provider-staging[^/]*|provider-d1-admin[^/]*|provider-r2-admin[^/]*|test/provider-(?:staging|d1-admin|r2-admin)[^/]*)\.(?:mjs|sql)", {"fast", "gateway", "security"}),
    (r"app/Views/customers/.*", {"fast", "ui", "sales-cash-customers", "print-export"}),
    (r"app/Views/(?:sales|cash_drawers|cashups|collections|expenses|expenses_categories)/.*", {"fast", "ui", "sales-cash-customers", "print-export", "security"}),
    (r"app/Views/(?:items|item_kits|receivings|suppliers|purchase_fx|supplier_payables|purchase_supplier_reports|fx_retail)/.*", {"fast", "ui", "purchase-fx-inventory", "sales-cash-customers", "print-export"}),
    (r"app/Views/(?:partial|people|reports)/.*", {"fast", "ui", "sales-cash-customers", "purchase-fx-inventory", "print-export", "security"}),
    (r"app/Language/.*", {"fast", "ui", "sales-cash-customers", "purchase-fx-inventory", "print-export"}),
    (r"public/(?:css|js|fonts|images)/.*", {"fast", "ui", "sales-cash-customers", "purchase-fx-inventory", "print-export", "security"}),
    (r"app/(?:Controllers/(?:Sales|Customers|Collections|Cash_drawers|Cashups|Expenses)\.php|Models/(?:Sale|Customer|CashDrawer|Customer_[A-Za-z_]+|Expense)\.php)", {"fast", "sales-cash-customers", "purchase-fx-inventory", "print-export", "database-matrix", "security"}),
    (r"app/(?:Controllers/(?:Items|Item_kits|Receivings|Suppliers|Purchase_fx|Supplier_payables|Fx_retail)\.php|Models/(?:Item|Item_[A-Za-z_]+|Receiving|Supplier|Stock_location)\.php)", {"fast", "purchase-fx-inventory", "sales-cash-customers", "print-export", "database-matrix", "security"}),
    (r"docs/(?!POS-56-ACCEPTANCE-MATRIX\.json$).*\.md", {"fast"}),
    (r"(?:README|CONTRIBUTING)\.md", {"fast"}),
)

def classify(paths, release=False, uncertain=None):
    """Conservative path closure. Unknown and ambiguous changes require full."""
    by_path = []
    selected = {"fast"}
    broad = []
    if release:
        broad.append("explicit release candidate")
    if uncertain:
        broad.append(uncertain)
    if any(not isinstance(path, str) for path in paths):
        broad.append("invalid non-string path")
        paths = [path for path in paths if isinstance(path, str)]
    for path in sorted(set(paths)):
        if (not isinstance(path, str) or not path or path.startswith("/") or
                "\\" in path or any(ord(x) < 32 or ord(x) == 127 for x in path) or
                any(p in ("", ".", "..") for p in path.split("/"))):
            broad.append("unsafe or ambiguous path")
            continue
        match = next((g for pattern, g in RULES if re.fullmatch(pattern, path)), None)
        if match is None:
            broad.append(f"unclassified or shared/critical path: {path}")
            by_path.append({"path": path, "reason": "full", "groups": list(GROUPS)})
        else:
            selected.update(match)
            by_path.append({"path": path, "reason": "mapped and dependent groups",
                            "groups": [g for g in GROUPS if g in match]})
    if broad:
        selected = FULL
    return {
        "format": 1, "mode": "shadow-advisory",
        "release_authorized": False, "reuse_authorized": False,
        "full_required": "full-acceptance" in selected,
        "required_groups": [g for g in GROUPS if g in selected],
        "not_selected_advisory": [g for g in GROUPS if g not in selected],
        "full_reasons": broad, "changes": by_path,
    }

def verify_required_suite_inventory(required, records, commit, trigger):
    """Pure contract for a future stable decision check, NOT an authorization.

    Callers must obtain complete trusted CI provider records independently;
    this function neither authenticates records nor grants test reuse/release.
    A future always-run gate must apply it to the exact required job inventory.
    """
    if (not re.fullmatch(r"[0-9a-f]{40}", commit or "") or
            trigger not in ("push", "pull_request") or not required or
            any(not isinstance(x, str) or not x for x in required) or
            len(set(required)) != len(required)):
        return False
    needed, seen = set(required), set()
    for row in records:
        if not isinstance(row, dict):
            return False
        group = row.get("group")
        if group not in needed or group in seen:
            return False
        if (row.get("head_sha") != commit or row.get("event") != trigger or
                row.get("status") != "completed" or row.get("conclusion") != "success" or
                type(row.get("run_id")) is not int or row["run_id"] < 1 or
                type(row.get("job_id")) is not int or row["job_id"] < 1):
            return False
        seen.add(group)
    return seen == needed

def git(*args):
    return subprocess.run(["git", *args], check=True, capture_output=True).stdout

def from_git(base, head, release=False):
    # Exact object IDs only; never interpolate event fields into a shell.
    if not all(re.fullmatch(r"[0-9a-f]{40}", x or "") for x in (base, head)):
        return classify([], release, "missing or non-exact commit identities")
    try:
        for x in (base, head):
            if git("rev-parse", "--verify", x + "^{commit}").decode().strip() != x:
                raise ValueError("commit identity")
        if subprocess.run(["git", "merge-base", "--is-ancestor", base, head],
                          capture_output=True).returncode:
            raise ValueError("base is not ancestor")
        raw = git("diff", "--raw", "-z", "--no-renames", base, head, "--")
        fields = raw.decode("utf-8", errors="strict").split("\0")
        if fields[-1] != "" or len(fields[:-1]) % 2:
            raise ValueError("unexpected diff record")
        paths = []
        for record, path in zip(fields[:-1:2], fields[1:-1:2]):
            match = re.fullmatch(r":([0-7]{6}) ([0-7]{6}) [a-f0-9]+ [a-f0-9]+ ([AMD])", record)
            if not match:
                raise ValueError("unrecognized diff status")
            oldmode, newmode, status = match.groups()
            ordinary = {"100644", "100755"}
            if ((status == "M" and (oldmode != newmode or oldmode not in ordinary)) or
                    (status == "A" and (oldmode != "000000" or newmode not in ordinary)) or
                    (status == "D" and (newmode != "000000" or oldmode not in ordinary))):
                raise ValueError("mode/type change or nonordinary file")
            paths.append(path)
        result = classify(paths, release)
    except (subprocess.SubprocessError, UnicodeError, ValueError, OSError):
        result = classify([], release, "exact trusted diff unavailable")
    result.update(base=base, head=head)
    return result

def main():
    p = argparse.ArgumentParser()
    p.add_argument("--base", required=True)
    p.add_argument("--head", required=True)
    p.add_argument("--release-candidate", action="store_true")
    a = p.parse_args()
    print(json.dumps(from_git(a.base, a.head, a.release_candidate), ensure_ascii=True, indent=2))

if __name__ == "__main__":
    main()
