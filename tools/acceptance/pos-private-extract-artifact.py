#!/usr/bin/env python3
"""Extract only the four verified regular artifact members on the disposable runner."""
import hashlib
import json
import os
from pathlib import Path
import stat
import sys
import zipfile

assert os.environ.get('GITHUB_ACTIONS') == 'true' and os.environ.get('GITHUB_REPOSITORY') == 'e-proo/pos'
folder = Path(sys.argv[1]).resolve()
temp = Path(os.environ['RUNNER_TEMP']).resolve()
assert temp in folder.parents
data = json.loads((folder/'evidence.json').read_text(encoding='utf8'))
assert data['state'] == 'exact_lab_artifacts_verified' and len(data['artifacts']) == 2 and data['release_authorized'] is False
names = {'manifest.json','release.zip','build-evidence.json','sbom.cdx.json'}
for name, record in zip(('base','candidate'),data['artifacts']):
    p=folder/(name+'.zip')
    assert p.is_file() and not p.is_symlink()
    with p.open('rb') as f:
        assert hashlib.file_digest(f,'sha256').hexdigest() == record['sha256']
    assert p.stat().st_size == record['bytes']
    target=folder/name;target.mkdir()
    with zipfile.ZipFile(p) as z:
        entries=z.infolist()
        assert len(entries)==4 and {e.filename for e in entries}==names
        assert sum(e.file_size for e in entries)<1024**3
        for e in entries:
            assert e.file_size>0 and not e.is_dir() and (not (e.external_attr>>16) or stat.S_IFMT(e.external_attr>>16) in (0,stat.S_IFREG)) and not(e.flag_bits&1)
            z.extract(e,target)
print('PASS exact four ordinary artifact members for prior and candidate.')
