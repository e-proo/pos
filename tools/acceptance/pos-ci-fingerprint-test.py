#!/usr/bin/env python3
import importlib.util
import os
from pathlib import Path
import subprocess
import tempfile
spec=importlib.util.spec_from_file_location("fp",Path(__file__).with_name("pos-ci-fingerprint.py"))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
env={"runner_image":"fixture-image-v1","os_build":"fixture-os-v1","architecture":"x64","toolchain":{"php":"8.4.29","mariadb":"11.8.9"},
     "fixture_sha256":"a"*64,"test_config_sha256":"b"*64}
def g(*args):return subprocess.check_output(["git",*args],stderr=subprocess.DEVNULL).decode().strip()
def commit(msg):
    g("add","-A");g("commit","-m",msg);return g("rev-parse","HEAD")
cwd=os.getcwd()
with tempfile.TemporaryDirectory(prefix="pos-fingerprint-") as tmp:
    os.chdir(tmp)
    try:
        g("init");g("config","user.email","fixture@example.invalid");g("config","user.name","fixture")
        Path("public/css").mkdir(parents=True);Path("public/css/customer.css").write_text("a")
        Path("composer.lock").write_text("locked-v1")
        a=commit("base")
        Path("public/css/customer.css").write_text("b");b=commit("css-only")
        x=m.compare(a,b,env)
        assert "ui" in x["changed_or_full_required"] and "native-runtime" in x["unchanged_input_advisory"]
        assert "full-acceptance" in x["changed_or_full_required"] and not x["reuse_authorized"]
        # Modified working tree is not the exact tested commit.
        Path("public/css/customer.css").write_text("local modification")
        assert m.fingerprints(b,env)==x["after"]
        Path("public/css/customer.css").write_text("b");Path("composer.lock").write_text("locked-v2");c=commit("dependency")
        assert not m.compare(b,c,env)["unchanged_input_advisory"]
        assert m.fingerprints(c,env)!=m.fingerprints(c,env|{"os_build":"changed"})
        assert m.fingerprints(c,env)!=m.fingerprints(c,env|{"fixture_sha256":"c"*64})
        Path("unknown.php").write_text("unclassified");d=commit("unknown")
        assert not m.compare(c,d,env)["unchanged_input_advisory"]
        Path("public/css/customer.css").rename("public/css/customer-new.css");e=commit("rename")
        assert "ui" in m.compare(d,e,env)["changed_or_full_required"]
        Path("public/css/customer-new.css").unlink();f=commit("delete")
        assert "ui" in m.compare(e,f,env)["changed_or_full_required"]
        Path("public/css/link.css").symlink_to("missing");h=commit("symlink")
        try:m.fingerprints(h,env)
        except ValueError:pass
        else:raise AssertionError("unsafe symlink inventory")
        try:m.environment_identity({})
        except ValueError:pass
        else:raise AssertionError("incomplete environment")
    finally:os.chdir(cwd)
print("PASS exact blob SHA256, CSS scope, lockfile and unknown path invalidation, dirty worktree immunity, environment/fixture drift, rename/delete, symlink and incomplete environment denial; advisory only")
