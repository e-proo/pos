# POS-57: first shadow impact planner

A read-only planner maps exact Git changes to proposed test groups, with conservative closure for unknown/shared/critical paths. It validates commit object IDs and ancestry; reads raw NUL-delimited changes; evaluates both paths of a rename as delete/add; any unusual type/mode, symlink, invalid path, missing history, or unknown path requires full coverage. Release request or manual full mode always requires full.

The workflow emits **shadow-advisory** only. It does not skip, cache, approve, sign or publish anything. In particular, cached artifacts and prior CI cannot be commercial evidence for a different source SHA. Existing full and focused workflows remain unchanged. Compare shadow suggestions against actual groups and instrument timing before enabling any selection or reuse. The next increment must define complete dependency fingerprints and verify signed, immutable evidence; no result reuse is authorized by this implementation.

Run locally:
```sh
python3 tools/acceptance/pos-ci-impact-test.py
python3 tools/acceptance/pos-ci-impact.py --base <full-40-char-ancestor-SHA> --head <full-40-char-HEAD-SHA>
```

For commercial candidates, use the full acceptance gate regardless of any shadow output. Compare manual/focused/full promotions; a missing or cancelled job never counts as passed.

## Always-running decision gate prerequisite

Before enabling selective scheduling, require a stable decision check which always runs even if an underlying conditional job is skipped. It must independently fetch the exact latest expected CI suite inventory, validate source run and job identities, and fail on any missing, skipped, cancelled, neutral, failed, incomplete, duplicate or wrong-commit required group. A manual targeted rerun is not evidence of required PR checks. GitHub has special handling for skipped checks; see its [required status check guidance](https://docs.github.com/en/pull-requests/how-tos/merge-and-close-pull-requests/troubleshooting-required-status-checks#handling-skipped-but-required-checks). The pure inventory verifier here proves negative cases only; it is **not** installed as a required status check and does not authenticate evidence or authorize skipping/releases. Production release collector/gates remain unchanged.
