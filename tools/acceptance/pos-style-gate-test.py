#!/usr/bin/env python3
import collections
import importlib.util
from pathlib import Path
import tempfile
import unittest
import json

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

if __name__ == '__main__':
    unittest.main()
