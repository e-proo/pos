#!/usr/bin/env python3
"""Compare complete PHP-CS-Fixer reports against a fixed, audited legacy snapshot.

Only new/increased proposed line changes fail this gate. Existing findings are
never hidden: both full reports and this summary are retained by CI. A parser
error, incomplete report, or unexpected linter exit is not a style pass.
"""
from __future__ import annotations

import argparse
import collections
import json
from pathlib import Path, PurePosixPath


def changed_lines(diff: str) -> collections.Counter[str]:
    changes: collections.Counter[str] = collections.Counter()
    in_hunk = False
    for line in diff.splitlines():
        if line.startswith("@@ "):
            in_hunk = True
        elif in_hunk and line.startswith(("-", "+")):
            changes[line] += 1
    if not changes:
        raise ValueError("A reported style violation has no changed lines")
    return changes


def load_report(path: Path) -> dict[str, collections.Counter[str]]:
    data = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(data, dict) or not isinstance(data.get("files"), list) or data.get("errors"):
        raise ValueError(f"Invalid or incomplete PHP-CS-Fixer report: {path}")
    reports: dict[str, collections.Counter[str]] = {}
    for item in data["files"]:
        name = item.get("name")
        diff = item.get("diff")
        if not isinstance(name, str) or not isinstance(diff, str):
            raise ValueError("Malformed style finding")
        relative = PurePosixPath(name)
        if relative.is_absolute() or ".." in relative.parts or not relative.parts:
            raise ValueError("Unsafe style finding path")
        clean = relative.as_posix()
        if clean in reports:
            raise ValueError(f"Duplicate report path: {clean}")
        reports[clean] = changed_lines(diff)
    return reports


def compare(
    baseline: dict[str, collections.Counter[str]],
    current: dict[str, collections.Counter[str]],
) -> dict[str, object]:
    regressions: dict[str, int] = {}
    for path, findings in current.items():
        new = findings - baseline.get(path, collections.Counter())
        if new:
            regressions[path] = sum(new.values())
    return {
        "baseline_files_with_findings": len(baseline),
        "current_files_with_findings": len(current),
        "cleaned_files": sorted(set(baseline) - set(current)),
        "new_or_worsened_files": regressions,
        "legacy_files_remaining": len(set(current) & set(baseline)),
        "status": "regression" if regressions else "no_new_style_debt",
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("baseline", type=Path)
    parser.add_argument("current", type=Path)
    parser.add_argument("summary", type=Path)
    args = parser.parse_args()
    result = compare(load_report(args.baseline), load_report(args.current))
    summary = json.dumps(result, ensure_ascii=False, indent=2)
    args.summary.write_text(summary + "\n", encoding="utf-8")
    print(summary)
    if result["new_or_worsened_files"]:
        print("New or worsened style findings. See current report for exact diffs.")
        return 1
    print("No new style debt above the audited legacy baseline; existing findings remain visible, not resolved.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
