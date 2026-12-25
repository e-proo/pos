"""Isolated regression: the actual evidence logger may print Arabic under CP1252."""
import ast
import importlib.util
from pathlib import Path
import sys

source = Path(__file__).with_name('pos56-financial-rehearsal.py')
tree = ast.parse(source.read_text(encoding='utf-8'))
setup = [n for n in tree.body if isinstance(n, ast.Expr) and isinstance(n.value, ast.Call) and isinstance(n.value.func, ast.Attribute) and n.value.func.attr == 'reconfigure']
assert len(setup) == 2 and sys.stdout.encoding.lower() == 'cp1252'
exec(compile(ast.Module(body=setup, type_ignores=[]), str(source), 'exec'))
spec = importlib.util.spec_from_file_location('phase1', Path(__file__).with_name('pos-phase1.py'))
h = importlib.util.module_from_spec(spec)
spec.loader.exec_module(h)
h.check(True, 'Arabic POS log', '\u0627\u0644\u0633\u0639\u0631')
try:
    h.check(False, 'Arabic failure still fails', '\u062e\u0637\u0623')
except AssertionError:
    print('PASS original financial assertions still fail closed')
else:
    raise AssertionError('logger suppressed a failed check')
