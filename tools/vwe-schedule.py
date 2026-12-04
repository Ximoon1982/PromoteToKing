#!/usr/bin/env python3
"""Persistent VWE scheduler, observe-only until explicitly enabled by administrator."""
import argparse
import contextlib
import fcntl
import importlib.util
import json
import os
from pathlib import Path
import time

def imp(name):
    s=importlib.util.spec_from_file_location(name,Path(__file__).with_name(name+".py"))
    m=importlib.util.module_from_spec(s);s.loader.exec_module(m);return m
pump=imp("vwe-pump")
qmod=pump.queue
sources=imp("vwe-sources")
DEFAULTS={
    "club-progress":{"mode":"observe","check_minutes":360,"min_minutes":360,"max_minutes":0},
    "trophy-spotlight":{"mode":"observe","check_minutes":60,"min_minutes":60,"max_minutes":0},
    "hall-of-fame":{"mode":"observe","check_minutes":15,"min_minutes":15,"max_minutes":0},
    "competition":{"mode":"observe","check_minutes":5,"min_minutes":15,"max_minutes":30}}
ACTIVE=qmod.ACTIVE|{"queued"}

def read(path,default):
    if not path.exists():return default
    qmod.require(not path.is_symlink() and path.stat().st_uid==os.getuid() and not(path.stat().st_mode&0o077)
                 and path.stat().st_size<=2_000_000,"Unsafe scheduling state")
    return qmod.load(path)

def policy(p):
    qmod.require(isinstance(p,dict) and set(p)=={"mode","check_minutes","min_minutes","max_minutes"},"Invalid policy fields")
    qmod.require(p["mode"] in ("off","observe","enabled"),"Invalid scheduling mode")
    for k in ("check_minutes","min_minutes"):
        qmod.require(type(p[k]) is int and 5<=p[k]<=1440,"Invalid scheduling interval")
    qmod.require(type(p["max_minutes"]) is int and (p["max_minutes"]==0 or p["min_minutes"]<=p["max_minutes"]<=1440),"Invalid maximum interval")
    return dict(p)

def config(root):
    data=read(root/"schedule-config.json",{"schema":1,"widgets":DEFAULTS})
    qmod.require(data.get("schema")==1 and set(data.get("widgets",{}))==set(DEFAULTS),"Invalid scheduling configuration")
    result={w:policy(p) for w,p in data["widgets"].items()}
    qmod.require(result["competition"]["max_minutes"]>0,"Competition requires a bounded refresh interval")
    return result

@contextlib.contextmanager
def lock(root):
    with (root/"schedule.lock").open("a") as f:
        try:fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:raise qmod.Network("Schedule busy; no changes made") from None
        yield

def trusted(root):
    # The release launcher supplies an independently manifest-verified marker.
    marker=os.environ.get("P2K_VWE_RELEASE_MARKER")
    if marker:
        m=qmod.load(Path(marker));head=qmod.revision(m["renderer_head"])
        qmod.require(m.get("schema")==1 and m.get("dispatch_ref")==qmod.RENDER_PREFIX+head,"Invalid release renderer marker")
        return head
    p=root/"trusted-head"
    qmod.require(not p.is_symlink() and p.stat().st_uid==os.getuid() and not(p.stat().st_mode&0o077),"Unsafe trusted rendering revision")
    return qmod.revision(p.read_text().strip())

def terminal(row,j,w):
    token=j["request_id"]
    if row.get("settled_request")==token:return
    row["settled_request"]=token
    row["last_request"]=token
    row["last_attempt"]=j["created_at"]
    info=j["schedule"][w]
    row["last_attempt_phase"]=info.get("phase")
    if w in j.get("staged",{}) and j["status"] in ("ready","partial_failure"):
        row["last_success"]=j["updated_at"]
        row["verify"]={"fingerprint":info["fingerprint"],"phase":info.get("phase")}
        row["next_check"]=0
        row["last_error"]=None
    else:
        row["last_error"]=j.get("widget_errors",{}).get(w) or j.get("last_error") or j["status"]
        row["verify"]=None
        if j["status"]=="blocked":row["blocked_request"]=token

def schedule(q,budget=20,now=None,reader=None,observe=sources.observe):
    now=time.time() if now is None else now
    start=time.monotonic()
    root=q.root
    with lock(root):
        cfg=config(root)
        state=read(root/"schedule-state.json",{"schema":1,"widgets":{}})
        qmod.require(state.get("schema")==1 and isinstance(state.get("widgets"),dict),"Invalid scheduling state")
        head=trusted(root)
        with q.lock():jobs=q.all()
        active=[j for j in jobs if j["status"] in ACTIVE]
        for w in DEFAULTS:
            row=state["widgets"].setdefault(w,{})
            scheduled=[j for j in jobs if isinstance(j.get("schedule"),dict) and w in j["schedule"]]
            if scheduled:
                j=scheduled[-1]
                row["last_request"]=j["request_id"]
                row["last_attempt"]=j["created_at"]
                row["last_attempt_phase"]=j["schedule"][w].get("phase")
                if j["status"] in qmod.TERMINAL:terminal(row,j,w)
            # A newer, verified manually staged video supersedes an ambiguous
            # scheduled dispatch only with explicit administrative intervention;
            # never redispatch an unresolved blocked job automatically.
            if row.get("mode")!=cfg[w]["mode"] and cfg[w]["mode"]=="observe":
                for key in ("shadow_baseline","shadow_last_attempt","shadow_phase"):row.pop(key,None)
            row["mode"]=cfg[w]["mode"]
            policy_hash=sources.digest(cfg[w])
            if row.get("policy_hash")!=policy_hash:
                row["policy_hash"]=policy_hash;row["next_check"]=0
        due=[w for w in DEFAULTS if cfg[w]["mode"]!="off" and
             now>=state["widgets"][w].get("next_check",0)
             and not any(w in j["widgets"] for j in active)]
        due.sort(key=lambda w:state["widgets"][w].get("next_check",0))
        ready={}
        reader=reader or sources.Reader(budget)
        def save():qmod.put(root/"schedule-state.json",state)
        state.update(at=now,activity={"status":"checking" if due else "idle","done":0,"total":len(due),"widget":None})
        save()
        for w in due:
            if time.monotonic()-start>=budget:break
            row=state["widgets"][w];p=cfg[w]
            state["activity"]["widget"]=w;save()
            row["last_check"]=now;row["next_check"]=now+p["check_minutes"]*60
            try:
                obs=observe(reader,w,now,head)
                if not obs["available"]:
                    row["decision"]=obs["reason"];row["last_error"]=None
                else:
                    fp=obs["fingerprint"];previous=row.get("observed")
                    row.update(observed=fp,confidence=obs.get("confidence"),note=obs.get("note",""),
                               phase=obs.get("phase"),last_error=None,
                               change="initial" if previous is None else "unchanged" if previous==fp else "changed")
                    boundary=obs.get("next_phase_at")
                    if boundary and boundary>now:row["next_check"]=min(row["next_check"],boundary)
                    verify=row.get("verify")
                    if verify:
                        # Accept a staged baseline only if the pre-render
                        # observation still matches after successful staging.
                        if fp==verify["fingerprint"]:
                            row["baseline"]=fp;row["baseline_phase"]=verify.get("phase")
                        row["verification"]="stable" if fp==verify["fingerprint"] else "changed-during-generation"
                        row["verify"]=None
                    shadow=p["mode"]=="observe"
                    baseline=row.get("shadow_baseline",row.get("baseline")) if shadow else row.get("baseline")
                    last_attempt=row.get("shadow_last_attempt",row.get("last_attempt",0)) if shadow else row.get("last_attempt",0)
                    last_success=row.get("shadow_last_attempt",row.get("last_success",0)) if shadow else row.get("last_success",0)
                    phase=row.get("shadow_phase",row.get("last_attempt_phase")) if shadow else row.get("last_attempt_phase")
                    age=now-last_attempt
                    changed=fp!=baseline
                    refresh=p["max_minutes"]>0 and now-last_success>=p["max_minutes"]*60
                    phase_change=(w=="competition" and phase is not None and phase!=obs.get("phase"))
                    can_generate=age>=p["min_minutes"]*60 or phase_change
                    if row.get("blocked_request"):
                        row["decision"]="blocked-dispatch-review"
                    elif not changed and not refresh:
                        row["decision"]="unchanged"
                    elif not can_generate:
                        row["decision"]="cooldown"
                        row["next_check"]=min(row["next_check"],last_attempt+p["min_minutes"]*60)
                    else:
                        reason="arena-phase-transition" if phase_change else "initial" if not baseline else "content-changed" if changed else "maximum-refresh"
                        row["decision"]="would-generate:"+reason if p["mode"]=="observe" else "due:"+reason
                        if p["mode"]=="enabled":ready[w]={"fingerprint":fp,"phase":obs.get("phase"),"reason":reason}
                        else:row.update(shadow_baseline=fp,shadow_last_attempt=now,shadow_phase=obs.get("phase"))
            except (sources.SourceError,KeyError,ValueError,TypeError,OSError) as e:
                row["decision"]="source-error"
                row["last_error"]=(type(e).__name__+": "+str(e))[:400]
                row["next_check"]=now+min(300,p["check_minutes"]*60)
            state["activity"]["done"]+=1;save()
            print("SCHEDULE",w,row.get("decision"),row.get("change",""),row.get("note",""),flush=True)
        request=None
        if ready:
            try:
                with q.lock():
                    jobs=q.all()
                    # Manual work retains priority. Recheck under the original
                    # lock, and never enqueue a duplicate pending widget.
                    if not any(j["status"] in ACTIVE for j in jobs):
                        qmod.require(trusted(root)==head,"Trusted revision changed during observation")
                        marker=os.environ.get("P2K_VWE_RELEASE_MARKER")
                        if marker:
                            public=qmod.load(Path(os.environ["P2K_VWE_STATE_FILE"]))
                            qmod.require(public.get("mode")=="slots" and public.get("public_release")==os.environ["P2K_VWE_PUBLIC_RELEASE"],"Public release switched; defer scheduling")
                        request=q.create(list(ready),head,schedule=ready,render_ref=qmod.RENDER_PREFIX+head if marker else None)
                        for w in ready:
                            row=state["widgets"][w]
                            row.update(last_request=request["request_id"],last_attempt=request["created_at"],
                                       last_attempt_phase=ready[w]["phase"],decision="queued:"+ready[w]["reason"])
                    else:
                        for w in ready:
                            state["widgets"][w].update(decision="deferred-queue-busy",next_check=now+60)
            except qmod.Network as e:
                if str(e)!="Queue busy; no changes made":raise
                for w in ready:state["widgets"][w].update(decision="deferred-queue-busy",next_check=now+60)
        state["activity"].update(status="complete",widget=None,elapsed_seconds=round(time.monotonic()-start,3))
        if state["activity"]["total"]:state["last_activity"]=dict(state["activity"])
        state["at"]=time.time();save()
        print("SCHEDULE",state["activity"]["done"],"/",len(due),"checked; request",request["request_id"] if request else "-",flush=True)
        return request

def cycle(q):
    start=time.monotonic()
    result=pump.pump(q,budget=35)
    if result["reason"]!="idle":return
    remaining=min(20,40-(time.monotonic()-start))
    if remaining<2:return
    try:
        request=schedule(q,budget=remaining)
        if request and time.monotonic()-start<40:
            pump.pump(q,budget=max(1,min(15,40-(time.monotonic()-start))))
    except qmod.Network as e:
        if str(e) not in ("Queue busy; no changes made","Schedule busy; no changes made"):raise
        print("SCHEDULE",str(e),flush=True)

def main():
    os.umask(0o077)
    ap=argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--root",type=Path,default=Path.home()/".p2k/vwe-github")
    sub=ap.add_subparsers(dest="command",required=True)
    sub.add_parser("cycle");sub.add_parser("tick");sub.add_parser("status")
    p=sub.add_parser("set");p.add_argument("widget",choices=list(DEFAULTS)+["all"])
    p.add_argument("--mode",choices=["off","observe","enabled"])
    p.add_argument("--check-minutes",type=int);p.add_argument("--min-minutes",type=int);p.add_argument("--max-minutes",type=int)
    p=sub.add_parser("review-blocked");p.add_argument("widget",choices=list(DEFAULTS));p.add_argument("request_id")
    a=ap.parse_args();q=qmod.Queue(a.root)
    if a.command=="cycle":cycle(q)
    elif a.command=="tick":schedule(q)
    elif a.command=="status":
        print(json.dumps({"config":config(q.root),"state":read(q.root/"schedule-state.json",{})},indent=2,ensure_ascii=False))
    elif a.command=="set":
        with lock(q.root):
            cfg=config(q.root)
            for w in DEFAULTS if a.widget=="all" else [a.widget]:
                p=cfg[w].copy()
                for key in p:
                    v=getattr(a,key,None)
                    if v is not None:p[key]=v
                cfg[w]=policy(p)
            qmod.require(cfg["competition"]["max_minutes"]>0,"Competition requires a bounded refresh interval")
            qmod.put(q.root/"schedule-config.json",{"schema":1,"widgets":cfg})
            state=read(q.root/"schedule-state.json",{"schema":1,"widgets":{}})
            for w in DEFAULTS if a.widget=="all" else [a.widget]:
                state["widgets"].setdefault(w,{})["next_check"]=0
            qmod.put(q.root/"schedule-state.json",state)
            print("Saved scheduling configuration")
    elif a.command=="review-blocked":
        with lock(q.root):
            state=read(q.root/"schedule-state.json",{"schema":1,"widgets":{}})
            row=state["widgets"].get(a.widget,{})
            qmod.require(row.get("blocked_request")==a.request_id,"Blocked request does not match")
            # Deliberate operator acknowledgment only; no automatic recovery
            # of an ambiguous dispatch. Does not alter the original job.
            row.pop("blocked_request");row["next_check"]=0
            qmod.put(q.root/"schedule-state.json",state)
            print("Blocked dispatch acknowledged")
if __name__=="__main__":
    try:main()
    except (qmod.Invalid,qmod.Network,sources.SourceError,OSError,KeyError,ValueError) as e:
        print("VWE scheduler:",str(e)[:800],flush=True);raise SystemExit(1)
