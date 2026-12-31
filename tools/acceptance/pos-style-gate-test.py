#!/usr/bin/env python3
import collections
import importlib.util
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import json
import shutil

spec = importlib.util.spec_from_file_location(
    "style_gate", Path(__file__).resolve().parents[1] / "quality" / "check-style-regression.py"
)
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)

def diff(*lines):
    return "--- before\n+++ after\n@@ -1 +1 @@\n" + "\n".join(lines)

class StyleGateTest(unittest.TestCase):
    def test_header_and_hunk_positions_are_not_findings(self):
        self.assertEqual(gate.changed_lines(diff("-old", "+new")), collections.Counter({"-old":1,"+new":1}))
        self.assertEqual(gate.changed_lines(diff("-old", "+new")), gate.changed_lines("--- a\n+++ b\n@@ -35 +40 @@\n-old\n+new"))
    def test_inherited_debt_and_reduction(self):
        baseline = {"a.php":gate.changed_lines(diff("-x","+ y","-foo","+bar"))}
        self.assertEqual(gate.compare(baseline, baseline)["status"], "no_new_style_debt")
        self.assertEqual(gate.compare(baseline, {"a.php":gate.changed_lines(diff("-x","+ y"))})["status"],"no_new_style_debt")
        self.assertEqual(gate.compare(baseline,{})["cleaned_files"],["a.php"])
    def test_new_and_increased_findings_fail(self):
        f = gate.changed_lines(diff("-x","+y"))
        self.assertEqual(gate.compare({"a.php":f},{"b.php":f})["status"],"regression")
        self.assertEqual(gate.compare({"a.php":f},{"a.php":f+f})["new_or_worsened_files"]["a.php"],2)
        self.assertEqual(gate.compare({"a.php":f},{"a.php":gate.changed_lines(diff("-z","+y"))})["status"],"regression")
    def test_invalid_report_is_not_a_pass(self):
        with tempfile.TemporaryDirectory() as temp:
            p=Path(temp)/"report.json"
            for payload in [{}, {"files":[],"errors":["fatal"]}, {"files":[{"name":"../escape.php","diff":diff("-x","+y")}]}, {"files":[{"name":"a.php","diff":"invalid"}]}]:
                p.write_text(json.dumps(payload))
                with self.assertRaises(ValueError): gate.load_report(p)


    def test_isolated_confirmation_preserves_strict_comparison(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = self.fixture_sources(root)
            # Existing edited file: fresh processes return matching legacy debt.
            (baseline / "a.php").write_text("old source")
            (current / "a.php").write_text("new source")
            old = gate.changed_lines(diff("-x", "+ y"))
            raw = gate.compare({"a.php": old}, {"a.php": gate.changed_lines(diff("-x", "+  y"))})
            with patch.object(gate, "isolated_report", side_effect=[old, old]) as isolated:
                result = gate.confirm_regressions(raw, baseline, current, root / "evidence")
            self.assertEqual(isolated.call_count, 2)
            self.assertEqual(result["status"], "no_new_style_debt")
            self.assertEqual(result["raw_new_or_worsened_files"], {"a.php": 1})
            self.assertFalse(result["isolated_confirmations"][0]["source_identical"])

    def test_isolated_new_or_increased_debt_still_fails(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = self.fixture_sources(root)
            (current / "a.php").write_text("new source")
            old = gate.changed_lines(diff("-x", "+ y"))
            real = old + gate.changed_lines(diff("-z", "+  z"))
            result = gate.compare({"a.php": old}, {"a.php": real})
            with patch.object(gate, "isolated_report", side_effect=[old, real]):
                result = gate.confirm_regressions(result, baseline, current, root / "evidence")
            self.assertEqual(result["status"], "regression")
            self.assertEqual(result["new_or_worsened_files"], {"a.php": 2})

    def test_unchanged_source_with_divergent_isolated_output_fails(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = self.fixture_sources(root)
            old = gate.changed_lines(diff("-x", "+ y"))
            raw = gate.compare({"a.php": old}, {"a.php": old + old})
            with patch.object(gate, "isolated_report", side_effect=[old, collections.Counter()]):
                result = gate.confirm_regressions(raw, baseline, current, root / "evidence")
            self.assertEqual(result["status"], "regression")
            self.assertFalse(result["isolated_confirmations"][0]["consistent"])

    def test_new_file_and_changed_config_never_confirmed(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = self.fixture_sources(root)
            (current / "new.php").write_text("new")
            debt = gate.changed_lines(diff("-x", "+ y"))
            with patch.object(gate, "isolated_report") as isolated:
                result = gate.confirm_regressions(gate.compare({}, {"new.php": debt}), baseline, current, root / "evidence")
                self.assertEqual(result["status"], "regression")
                (current / ".php-cs-fixer.no-header.php").write_text("different rules")
                result = gate.confirm_regressions(gate.compare({}, {"a.php": debt}), baseline, current, root / "evidence")
                self.assertEqual(result["status"], "regression")
                isolated.assert_not_called()

    def test_different_vendor_and_failed_recheck_never_pass(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = self.fixture_sources(root)
            debt = gate.changed_lines(diff("-x", "+ y"))
            with patch.object(gate, "isolated_report", side_effect=ValueError("formatter failed")):
                with self.assertRaises(ValueError):
                    gate.confirm_regressions(gate.compare({}, {"a.php": debt}), baseline, current, root / "evidence")
            (baseline / "vendor").unlink()
            (baseline / "vendor").mkdir()
            with patch.object(gate, "isolated_report") as isolated:
                result = gate.confirm_regressions(gate.compare({}, {"a.php": debt}), baseline, current, root / "evidence")
                self.assertEqual(result["status"], "regression")
                isolated.assert_not_called()

    def test_real_fixer_rejects_new_formatting_debt(self):
        repo = Path(__file__).resolve().parents[2]
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            baseline, current = root / "baseline", root / "current"
            for source in (baseline, current):
                (source / "app").mkdir(parents=True)
                (source / "public").mkdir()
                (source / "admin/starter/builds").mkdir(parents=True)
                (source / "vendor").symlink_to(repo / "vendor", target_is_directory=True)
                for name in (".php-cs-fixer.no-header.php", "composer.json"):
                    shutil.copyfile(repo / name, source / name)
            path = "app/Example.php"
            (baseline / path).write_text("<?php\n\nfunction example(): int\n{\n    return 1;\n}\n")
            (current / path).write_text("<?php\nfunction example( ):int{return  1;}\n")
            before = gate.isolated_report(baseline, path, root / "baseline.json")
            after = gate.isolated_report(current, path, root / "current.json")
            self.assertFalse(before)
            self.assertTrue(after)
            result = gate.confirm_regressions(
                gate.compare({}, {path: after}), baseline, current, root / "evidence",
            )
            self.assertEqual(result["status"], "regression")
            self.assertGreater(result["new_or_worsened_files"][path], 0)

    @staticmethod
    def fixture_sources(root):
        baseline, current = root / "baseline", root / "current"
        for source in (baseline, current):
            source.mkdir()
            (source / ".php-cs-fixer.no-header.php").write_text("same rules")
            (source / "a.php").write_text("same source")
        (current / "vendor").mkdir()
        (baseline / "vendor").symlink_to(current / "vendor", target_is_directory=True)
        return baseline, current

if __name__ == '__main__':
    unittest.main()
