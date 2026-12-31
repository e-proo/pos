#!/usr/bin/env python3
"""Compare complete PHP-CS-Fixer reports against a fixed, audited legacy snapshot.

Only new/increased proposed line changes fail this gate. Existing findings are
never hidden: both full reports, any isolated confirmation reports and the
summary are retained by CI. Apparent regressions are verified with the same
rules in fresh processes when source roots are supplied. A parser error,
incomplete report, or unexpected linter exit is not a style pass.
"""
from __future__ import annotations

import argparse
import collections
import json
import subprocess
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


def isolated_report(source: Path, path: str, evidence: Path) -> collections.Counter[str]:
    """Run the original rules on exactly one file in a fresh fixer process."""
    command = [
        "php", "vendor/bin/php-cs-fixer", "fix", "--dry-run",
        "--config=.php-cs-fixer.no-header.php", "--using-cache=no",
        "--format=json", "--diff", "--show-progress=none", "--sequential",
        "--path-mode=intersection", "--", path,
    ]
    with evidence.open("wb") as report, evidence.with_suffix(".stderr").open("wb") as stderr:
        result = subprocess.run(command, cwd=source, stdout=report, stderr=stderr, check=False)
    if result.returncode not in (0, 8):
        raise ValueError(f"Isolated PHP-CS-Fixer failed for {path}: exit {result.returncode}")
    findings = load_report(evidence)
    if set(findings) - {path} or (result.returncode == 8) != bool(findings):
        raise ValueError(f"Inconsistent isolated PHP-CS-Fixer report for {path}")
    return findings.get(path, collections.Counter())


def confirm_regressions(
    result: dict[str, object], baseline_source: Path, current_source: Path, evidence: Path,
) -> dict[str, object]:
    """Confirm apparent regressions with the same rules in fresh processes.

    The fixer retains binary-operator alignment state across files. Parallel
    worker partitioning or a different preceding file can alter proposed spaces
    even when the source is identical. Compare the complete isolated proposals
    with the same strict counter comparison, including for edited legacy files.
    New files, changed configs, different vendor installations and independently
    reproduced regressions cannot be cleared.
    Both full reports and each isolated report remain available for audit.
    """
    regressions = dict(result["new_or_worsened_files"])
    result["raw_new_or_worsened_files"] = regressions.copy()
    result["isolated_confirmations"] = []
    if not regressions:
        return result

    baseline_source = baseline_source.resolve(strict=True)
    current_source = current_source.resolve(strict=True)
    config = ".php-cs-fixer.no-header.php"
    if (
        (baseline_source / config).read_bytes() != (current_source / config).read_bytes()
        or (baseline_source / "vendor").resolve(strict=True) != (current_source / "vendor").resolve(strict=True)
    ):
        return result

    for index, path in enumerate(sorted(regressions)):
        before, after = baseline_source / path, current_source / path
        if (
            not before.is_file() or not after.is_file()
            or before.resolve() != before or after.resolve() != after
        ):
            continue

        evidence.mkdir(parents=True, exist_ok=True)
        base_report = evidence / f"{index:04d}-baseline.json"
        current_report = evidence / f"{index:04d}-current.json"
        base_findings = isolated_report(baseline_source, path, base_report)
        current_findings = isolated_report(current_source, path, current_report)
        confirmed = current_findings - base_findings
        same_source = before.read_bytes() == after.read_bytes()
        # An identical input must yield identical output in independent runs.
        # Otherwise this evidence is itself unstable, not a pass.
        consistent = not same_source or base_findings == current_findings
        result["isolated_confirmations"].append({
            "path": path,
            "baseline_report": base_report.name,
            "current_report": current_report.name,
            "source_identical": same_source,
            "consistent": consistent,
            "isolated_new_or_worsened_lines": sum(confirmed.values()),
        })
        if consistent and not confirmed:
            del regressions[path]
        elif confirmed:
            regressions[path] = sum(confirmed.values())

    result["new_or_worsened_files"] = regressions
    result["status"] = "regression" if regressions else "no_new_style_debt"
    return result


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("baseline", type=Path)
    parser.add_argument("current", type=Path)
    parser.add_argument("summary", type=Path)
    parser.add_argument("--baseline-source", type=Path)
    parser.add_argument("--current-source", type=Path)
    args = parser.parse_args()
    if (args.baseline_source is None) != (args.current_source is None):
        parser.error("Both source roots are required for isolated confirmation")
    result = compare(load_report(args.baseline), load_report(args.current))
    if args.baseline_source is not None:
        result = confirm_regressions(
            result, args.baseline_source, args.current_source, args.summary.parent / "isolated",
        )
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
