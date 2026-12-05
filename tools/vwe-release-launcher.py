#!/usr/bin/env python3
"""Stable private VWE launcher; select only the sealed *public* release."""
import argparse
import contextlib
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import sys
import tempfile

FILES=("vwe-queue.py","vwe-pump.py","vwe-schedule.py","vwe-sources.py","vwe-release-launcher.py","vwe-release.json")
LEGACY_HEAD="cc2ea730e573828a1fdc9de948676900ce382816"
SHA=re.compile(r"[0-9a-f]{40}\Z")
DIGEST=re.compile(r"[0-9a-f]{64}\Z")
RID=re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,119}\Z")

def need(ok,message):
    if not ok:raise ValueError(message)

def read(path,limit=2_000_000):
    need(path.is_file() and not path.is_symlink() and path.stat().st_size<=limit,"Missing/unsafe file: "+path.name)
    return path.read_bytes()

def data(path):return json.loads(read(path))
def sha(b):return hashlib.sha256(b).hexdigest()

def select(control):
    state=data(control/"state.json")
    rid=state.get("public_release","")
    head=state.get("public_source_head","")
    digest=state.get("public_manifest_sha256","")
    need(state.get("mode")=="slots" and isinstance(rid,str) and RID.fullmatch(rid)
         and isinstance(head,str) and SHA.fullmatch(head) and isinstance(digest,str) and DIGEST.fullmatch(digest),
         "No valid promoted release pointer")
    slot=control/"releases"/rid
    runtime=control/"runtime-trees"/rid
    sm=data(slot/"meta/slot.json");rm=data(runtime/"meta/runtime.json")
    need(sm.get("release_id")==rid and sm.get("source_head")==head and sm.get("sealed") is True
         and sm.get("manifest_sha256")==digest and rm.get("release_id")==rid and rm.get("slot_manifest_sha256")==digest
         and read(slot/"meta/SEALED").decode().strip()==digest,"Release seal or runtime identity mismatch")
    raw=read(slot/"meta/manifest.tsv",32_000_000)
    need(sha(raw)==digest,"Release manifest checksum mismatch")
    entries={}
    for line in raw.decode().splitlines():
        h,size,method,path=line.split("\t",3)
        if path.startswith("tools/vwe-"):
            need(path not in entries,"Duplicate VWE manifest entry")
            entries[path]=(h,int(size))
    app=runtime/"app"
    tools=app/"tools"
    marker="tools/vwe-release.json"
    if marker not in entries:
        need(head==LEGACY_HEAD,"Active release does not contain a compatible VWE worker")
        return {"release_id":rid,"public_head":head,"mode":"legacy"}
    need(tools.is_dir() and not tools.is_symlink() and not app.is_symlink(),"Unsafe release tools directory")
    for name in FILES:
        path="tools/"+name
        need(path in entries,"Incomplete VWE release payload: "+name)
        b=read(tools/name)
        need(entries[path]==(sha(b),len(b)),"Release worker checksum mismatch: "+name)
    m=data(tools/"vwe-release.json")
    rh=m.get("renderer_head","")
    need(m.get("schema")==1 and isinstance(rh,str) and SHA.fullmatch(rh)
         and m.get("dispatch_ref")=="vwe-render/"+rh,"Invalid release renderer marker")
    return {"release_id":rid,"public_head":head,"mode":"release","tools":tools,"renderer_head":rh}

def private(root):
    need(root.is_dir() and not root.is_symlink() and root.stat().st_uid==os.getuid()
         and not (root.stat().st_mode&0o077),"Unsafe private VWE root")

def put(path,b,mode=0o600):
    fd,tmp=tempfile.mkstemp(prefix=".vwe-",dir=path.parent)
    try:
        with os.fdopen(fd,"wb") as f:
            os.fchmod(f.fileno(),mode);f.write(b);f.flush();os.fsync(f.fileno())
        os.replace(tmp,path)
    finally:
        if os.path.exists(tmp):os.unlink(tmp)

@contextlib.contextmanager
def lock(path):
    with path.open("a") as f:
        fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
        yield

SHIM=b'''#!/bin/bash
set -u
umask 077
DIR="$HOME/.p2k/vwe-github"
timeout 70s /usr/bin/python3 -B -u "$DIR/vwe-release-launcher.py" --root "$DIR" cycle >"$DIR/pump-last.log.new" 2>&1
rc=$?
mv -f "$DIR/pump-last.log.new" "$DIR/pump-last.log"
printf '{"at":%s,"exit":%s}\\n' "$(date +%s)" "$rc" >"$DIR/pump.json.new"
mv -f "$DIR/pump.json.new" "$DIR/pump.json"
exit "$rc"
'''

def install(root,control,expected):
    private(root)
    with lock(root/"pump.lock"),lock(root/"queue.lock"):
        active=select(control)
        need(active["mode"]=="release" and active["public_head"]==expected,"Promote the expected unified release before migration")
        for p in (root/"jobs").glob("*.json"):
            j=data(p)
            need(j.get("status") not in ("queued","dispatching"),"Pending dispatch; complete it before launcher migration")
        # Only the initial pre-migration rollback needs a private compatibility
        # copy. Future releases select their own code directly from the slot.
        legacy=root/"legacy-worker"
        cfg=root/"launcher.json"
        if cfg.exists():
            old=data(cfg)
            need(old.get("schema")==1 and old.get("control")==str(control),"Existing launcher configuration differs")
            need(legacy.is_dir() and not legacy.is_symlink(),"Legacy compatibility worker missing")
            legacy_head=old["legacy_head"]
            for name in ("vwe-queue.py","vwe-pump.py"):
                need(sha(read(legacy/name))==old["legacy_hashes"][name],"Legacy worker checksum mismatch")
            conf=old
        else:
            legacy.mkdir(mode=0o700,exist_ok=True)
            private(legacy)
            need(set(p.name for p in legacy.iterdir())<= {"vwe-queue.py","vwe-pump.py"},"Unexpected files in legacy worker")
            legacy_head=active["renderer_head"]
            hashes={}
            for name in ("vwe-queue.py","vwe-pump.py"):
                b=read(active["tools"]/name);put(legacy/name,b,0o700);hashes[name]=sha(b)
            conf={"schema":1,"control":str(control),"legacy_head":legacy_head,"legacy_hashes":hashes}
        backup=root/"vwe-pump.sh.before-release-launcher"
        if not backup.exists():put(backup,read(root/"vwe-pump.sh"),0o700)
        oldhead=root/"trusted-head.before-release-launcher"
        if not oldhead.exists():put(oldhead,read(root/"trusted-head"))
        # Old UI uses this private head only when rolled back to the original
        # pre-migration slot. New UI uses its own release marker.
        put(root/"trusted-head",(legacy_head+"\n").encode())
        put(root/"vwe-release-launcher.py",read(active["tools"]/"vwe-release-launcher.py"),0o700)
        put(cfg,(json.dumps(conf,indent=2)+"\n").encode())
        put(root/"vwe-pump.sh",SHIM,0o700)
        print("VWE release launcher installed; public",active["release_id"],"renderer",active["renderer_head"],flush=True)

def command(root):
    private(root)
    c=data(root/"launcher.json")
    need(c.get("schema")==1 and SHA.fullmatch(c.get("legacy_head","")),"Invalid launcher configuration")
    control=Path(c["control"])
    need(control.is_absolute(),"Invalid release-control path")
    active=select(control)
    env=os.environ.copy()
    for k in ("P2K_VWE_LEGACY_HEAD","P2K_VWE_RELEASE_MARKER","P2K_VWE_STATE_FILE","P2K_VWE_PUBLIC_RELEASE"):
        env.pop(k,None)
    if active["mode"]=="release":
        tools=active["tools"]
        env.update(P2K_VWE_RELEASE_MARKER=str(tools/"vwe-release.json"),P2K_VWE_STATE_FILE=str(control/"state.json"),
                   P2K_VWE_PUBLIC_RELEASE=active["release_id"])
        script=tools/"vwe-schedule.py";args=["--root",str(root),"cycle"]
    else:
        tools=root/"legacy-worker"
        need(tools.is_dir() and not tools.is_symlink(),"Legacy worker unavailable")
        for name in ("vwe-queue.py","vwe-pump.py"):
            need(sha(read(tools/name))==c["legacy_hashes"][name],"Legacy worker checksum mismatch")
        env["P2K_VWE_LEGACY_HEAD"]=c["legacy_head"]
        script=tools/"vwe-pump.py";args=["--root",str(root),"--budget","40","--max-steps","8"]
    return active,env,[sys.executable,"-B","-u",str(script),*args]

def main():
    os.umask(0o077)
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--root",type=Path,default=Path.home()/".p2k/vwe-github")
    sub=ap.add_subparsers(dest="action",required=True)
    p=sub.add_parser("install");p.add_argument("--control",type=Path,required=True);p.add_argument("--expected-head",required=True)
    sub.add_parser("cycle");sub.add_parser("status")
    a=ap.parse_args()
    if a.action=="install":install(a.root,a.control,a.expected_head)
    else:
        active,env,args=command(a.root)
        print("VWE public release:",active["release_id"],"mode:",active["mode"],"renderer:",active.get("renderer_head","legacy-pinned"),flush=True)
        if a.action=="cycle":os.execve(sys.executable,args,env)
if __name__=="__main__":
    try:main()
    except (ValueError,OSError,KeyError,TypeError) as e:
        print("VWE release launcher:",str(e)[:800],flush=True);raise SystemExit(1)
