#!/usr/bin/env python3
"""POS-57 advisory SHA-256 input inventory; never a trust or release gate."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import re
import subprocess

spec = importlib.util.spec_from_file_location("impact", Path(__file__).with_name("pos-ci-impact.py"))
impact = importlib.util.module_from_spec(spec)
spec.loader.exec_module(impact)

def digest(v):
    return hashlib.sha256(json.dumps(v, sort_keys=True, ensure_ascii=True, separators=(",", ":")).encode()).hexdigest()

def git(*args):
    return subprocess.run(["git", *args], capture_output=True, check=True).stdout

def environment_identity(env):
    # Public observed tool/runner identities only; not secrets or customer data.
    required = {"runner_image", "os_build", "architecture", "toolchain", "fixture_sha256", "test_config_sha256"}
    if not isinstance(env, dict) or set(env) != required:
        raise ValueError("incomplete observed environment identity")
    for k in ("runner_image", "os_build", "architecture"):
        if not isinstance(env[k], str) or not 1 <= len(env[k]) <= 200 or re.search(r"[\x00-\x1f]", env[k]):
            raise ValueError("invalid environment identity")
    if (not isinstance(env["toolchain"], dict) or not env["toolchain"] or
            any(not isinstance(k,str) or not re.fullmatch(r"[A-Za-z0-9_.-]{1,80}",k) or not isinstance(v,str) or not 1<=len(v)<=200 or re.search(r"[\x00-\x1f]",v) for k,v in env["toolchain"].items())):
        raise ValueError("invalid toolchain identity")
    for k in ("fixture_sha256", "test_config_sha256"):
        if not isinstance(env[k], str) or not re.fullmatch(r"[a-f0-9]{64}",env[k]):
            raise ValueError("missing fixture/config digest")
    return digest(env)

def inventory(commit):
    if not re.fullmatch(r"[a-f0-9]{40}",commit or "") or git("rev-parse","--verify",commit+"^{commit}").decode().strip()!=commit:
        raise ValueError("exact commit unavailable")
    raw=git("ls-tree","-r","-z","--full-tree",commit)
    fields=raw.decode("utf-8","strict").split("\0")
    if fields[-1] != "" or len(fields) > 100001:
        raise ValueError("unsupported tree size")
    items=[]
    for row in fields[:-1]:
        m=re.fullmatch(r"(100644|100755) blob ([a-f0-9]{40})\t([^\x00-\x1f\x7f]+)",row)
        if not m:
            raise ValueError("nonordinary tracked file or ambiguous path")
        mode,obj,path=m.groups()
        if "\\" in path or any(x in ("",".","..") for x in path.split("/")):
            raise ValueError("unsafe tracked path")
        items.append((path,mode,obj))
    return sorted(items)

def object_hashes(items):
    # Read actual bytes, not working-tree contents. Repeated Git blob IDs
    # hash once, and each path/mode remains in its group record.
    results={}
    total=0
    with subprocess.Popen(["git","cat-file","--batch"],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL) as p:
        try:
            for _,_,obj in items:
                if obj in results:
                    continue
                p.stdin.write((obj+"\n").encode());p.stdin.flush()
                header=p.stdout.readline().decode("ascii","strict").split()
                if len(header)!=3 or header[:2]!=[obj,"blob"] or not header[2].isdigit():
                    raise ValueError("Git object unavailable or not a blob")
                size=int(header[2]);total+=size
                if size>128*1024**2 or total>2*1024**3:
                    raise ValueError("advisory inventory size limit")
                h=hashlib.sha256();left=size
                while left:
                    block=p.stdout.read(min(left,1024**2))
                    if not block:raise ValueError("short blob")
                    left-=len(block);h.update(block)
                if p.stdout.read(1)!=b"\n":raise ValueError("missing blob terminator")
                results[obj]=h.hexdigest()
        except BaseException:
            p.kill()
            p.wait(timeout=10)
            raise
        finally:
            p.stdin.close()
        try:
            if p.wait(timeout=10)!=0:raise ValueError("cannot verify blob inventory")
        except subprocess.TimeoutExpired:
            p.kill()
            p.wait(timeout=10)
            raise
    return results

def fingerprints(commit, env):
    env_digest=environment_identity(env)
    rows=inventory(commit);hashes=object_hashes(rows)
    # Policy changes invalidate every group even if path matches are identical.
    policy=hashlib.sha256(Path(impact.__file__).read_bytes()+Path(__file__).read_bytes()).hexdigest()
    records={g:[] for g in impact.GROUPS}
    unknown=0
    for path,mode,obj in rows:
        groups=impact.classify([path])["required_groups"]
        if "full-acceptance" in groups:unknown+=1
        for g in set(groups)|{"full-acceptance"}:
            records[g].append([path,mode,hashes[obj]])
    return {"format":1,"mode":"shadow-advisory","reuse_authorized":False,"release_authorized":False,
            "commit":commit,"policy_sha256":policy,"environment_sha256":env_digest,"unknown_shared_files":unknown,
            "groups":{g:{"files":len(v),"input_sha256":digest([g,policy,env_digest,v])} for g,v in records.items()}}

def compare(before,after,env):
    a=fingerprints(before,env);b=fingerprints(after,env)
    # A match is only advice, never test success or proof that a prior job ran.
    return {"format":1,"mode":"shadow-advisory","reuse_authorized":False,"release_authorized":False,
            "before":a,"after":b,"unchanged_input_advisory":[g for g in impact.GROUPS if g!="full-acceptance" and a["groups"][g]==b["groups"][g]],
            "changed_or_full_required":[g for g in impact.GROUPS if g=="full-acceptance" or a["groups"][g]!=b["groups"][g]]}

def main():
    ap=argparse.ArgumentParser()
    ap.add_argument("--base",required=True);ap.add_argument("--head",required=True);ap.add_argument("--environment-json",required=True)
    args=ap.parse_args()
    try:
        env=json.loads(Path(args.environment_json).read_text(encoding="utf-8"))
        if not all(re.fullmatch(r"[0-9a-f]{40}",x or "") for x in (args.base,args.head)) or subprocess.run(["git","merge-base","--is-ancestor",args.base,args.head],capture_output=True).returncode:
            raise ValueError("exact ancestor range required")
        result=compare(args.base,args.head,env)
    except (ValueError,UnicodeError,OSError,subprocess.SubprocessError):
        result={"format":1,"mode":"shadow-advisory","reuse_authorized":False,"release_authorized":False,
                "unchanged_input_advisory":[],"changed_or_full_required":list(impact.GROUPS),"blocked":"unverified inventory or environment"}
    print(json.dumps(result,ensure_ascii=True,indent=2))

if __name__=="__main__":main()
