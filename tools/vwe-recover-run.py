#!/usr/bin/env python3
"""Reopen a falsely rejected run only after verifying its original identity."""
import argparse
import importlib.util
import os
from pathlib import Path
import time

spec=importlib.util.spec_from_file_location("vwe_queue",Path(__file__).with_name("vwe-queue.py"))
qmod=importlib.util.module_from_spec(spec);spec.loader.exec_module(qmod)

def recover(q,rid,run_id):
    j=q.get(rid)
    qmod.require(j["request_id"]==rid and j.get("run_id")==qmod.run_number(run_id),
                 "Local request/run ID mismatch")
    if j["status"] in ("running","collecting","ready"):
        # Idempotent when the installer is re-run.
        print("Already "+j["status"]+": "+rid)
        return j
    qmod.require(j["status"]=="failed" and not j.get("staged") and "report" not in j
                 and str(j.get("last_error","")).startswith("Validation failed: Unexpected GitHub run identity"),
                 "Request is not an identity-only failure")
    qmod.require(not any(x["request_id"]!=rid and x["status"] in qmod.ACTIVE|{"queued"}
                         and set(x["widgets"])&set(j["widgets"]) for x in q.all()),
                 "Another request is active for this widget")
    remote=q.api("/actions/runs/"+j["run_id"])
    # Do NOT modify source_head, run_id, request_id, or expected artifact identity.
    original=dict(j)
    q.identify_run(j,remote,allow_settle=False)
    qmod.require(remote["status"]=="completed" and remote.get("conclusion")=="success",
                 "Original remote run is not successfully completed")
    backup=q.root/"identity-recovery"
    backup.mkdir(mode=0o700,exist_ok=True)
    qmod.require(not backup.is_symlink() and backup.stat().st_uid==os.getuid()
                 and not (backup.stat().st_mode&0o077),"Unsafe recovery directory")
    record=backup/(qmod.request_id(rid)+".json")
    if not record.exists():
        qmod.put(record,original)
    j["status"]="running";j["next_at"]=0;j["errors"]=0
    j["recovery"]={"at":time.time(),"previous_error":j.pop("last_error"),"reason":"identity-verified"}
    q.save(j)
    print("Reopened verified original run "+j["run_id"]+" for "+rid)
    return j

def main():
    os.umask(0o077)
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--root",type=Path,default=Path.home()/".p2k/vwe-github")
    ap.add_argument("request_id")
    ap.add_argument("run_id")
    a=ap.parse_args()
    q=qmod.Queue(a.root)
    token=a.root/"token"
    qmod.require(not token.is_symlink() and token.stat().st_uid==os.getuid()
                 and not (token.stat().st_mode&0o077),"Token file must be private")
    q.github=qmod.GitHub(token.read_text().strip())
    with q.lock():recover(q,a.request_id,a.run_id)
if __name__=="__main__":
    try:main()
    except (qmod.Invalid,qmod.Network,OSError,KeyError,ValueError) as e:
        print("VWE recovery: "+str(e)[:800]);raise SystemExit(1)
