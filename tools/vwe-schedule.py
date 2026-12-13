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
from datetime import datetime, timezone
from urllib.parse import urlencode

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


def publication_config(root):
    data=read(root/"publication-config.json",{"schema":1,"widgets":{w:False for w in DEFAULTS}})
    qmod.require(data.get("schema")==1 and isinstance(data.get("widgets"),dict)
                 and set(data["widgets"])==set(DEFAULTS) and all(type(v) is bool for v in data["widgets"].values()),
                 "Invalid publication configuration")
    return data["widgets"]

def public_data():
    marker=os.environ.get("P2K_VWE_RELEASE_MARKER")
    if not marker:return None
    data=Path(marker).parent.parent/"data"
    qmod.require(data.is_dir(),"Public shared data unavailable")
    return data.resolve()

def local_json(path,default=None):
    if not path.exists():return default
    qmod.require(path.is_file() and not path.is_symlink() and path.stat().st_size<=2_000_000,"Unsafe public state file")
    return qmod.load(path)

def selection(data):
    if data is None:return None
    raw=local_json(data/"events-showcase.json")
    if raw is None:return None
    qmod.require(type(raw.get("revision")) is int and isinstance(raw.get("items"),list)
                 and isinstance(raw.get("arenas"),list),"Invalid Competition configuration")
    items=[sources.subset(i,("matchId","urgent")) for i in raw["items"] if i.get("enabled") is not False]
    arenas=[sources.subset(a,("name","link","startAt","durationMinutes","timeControl","duration"))
            for a in raw["arenas"] if a.get("active") is True]
    return {"revision":raw["revision"],"digest":sources.digest({"items":items,"arenas":arenas})}

def widget_settings(data,w):
    raw=local_json(data/"widgets/config.json",{"widgets":{}})
    qmod.require(isinstance(raw,dict) and isinstance(raw.get("widgets"),dict),"Invalid widget settings")
    return raw["widgets"].get(w,{})

def release_guard():
    state=Path(os.environ["P2K_VWE_STATE_FILE"])
    public=qmod.load(state)
    qmod.require(public.get("mode")=="slots" and public.get("public_release")==os.environ["P2K_VWE_PUBLIC_RELEASE"],
                 "Public release switched; publication deferred")

@contextlib.contextmanager
def file_lock(path,shared=False):
    # Same lock files as Release Control, Widgets and Events Showcase PHP.
    fd=os.open(path,os.O_CREAT|os.O_RDWR|os.O_NOFOLLOW,0o600)
    with os.fdopen(fd,"a") as f:
        try:fcntl.flock(f,(fcntl.LOCK_SH if shared else fcntl.LOCK_EX)|fcntl.LOCK_NB)
        except BlockingIOError:raise qmod.Network("Publication lock busy") from None
        yield

def safe_bytes(path,limit=2_000_000):
    qmod.require(path.is_file() and not path.is_symlink() and 0<path.stat().st_size<=limit,"Unsafe staged or public file")
    return path.read_bytes()

def qualified_bytes(q,j,w):
    # Revalidate the exact on-disk staged artifact against the qualified
    # manifest and report; never trust a job's arbitrary filesystem path.
    import io,zipfile
    rid=qmod.request_id(j["request_id"])
    path=q.stage/rid/w
    qmod.require(not (q.stage/rid).is_symlink() and path.is_dir() and not path.is_symlink(),"Unsafe staging directory")
    manifest=qmod.json_bytes(safe_bytes(path/"manifest.json"))
    names=["manifest.json"]+[f["name"] for f in manifest["files"]]
    qmod.require(len(names)<=12 and len(names)==len(set(names)),"Invalid staged manifest")
    raw=io.BytesIO()
    with zipfile.ZipFile(raw,"w",zipfile.ZIP_DEFLATED) as z:
        for name in names:
            qmod.require(isinstance(name,str) and Path(name).name==name and name not in (".",".."),"Unsafe staged filename")
            z.writestr(name,safe_bytes(path/name))
    files=qmod.validate_widget(raw.getvalue(),j,w)
    b=files[w+".mp4"];staged=j["staged"][w]
    qmod.require(staged["bytes"]==len(b) and staged["sha256"]==qmod.sha(b),"Staged job checksum mismatch")
    return b

def publish(q,j,w,data,expected_selection,expected_settings,now):
    """Automatic publication of a current, qualified scheduled artifact only."""
    qmod.require(data is not None and os.environ.get("P2K_VWE_RELEASE_MARKER"),"Publication requires the promoted release")
    qmod.require(j["status"] in ("ready","partial_failure") and w in j.get("staged",{}),"No qualified staged video")
    info=j["schedule"][w]
    qmod.require(info.get("publish") is True and info.get("release")==os.environ["P2K_VWE_PUBLIC_RELEASE"]
                 and j["source_head"]==trusted(q.root),"Generation not eligible for this release")
    b=qualified_bytes(q,j,w);digest=qmod.sha(b)
    widget_dir=data/"widgets"
    dest=widget_dir/"video-poc"
    if w!="club-progress":dest=dest/w
    # The only intentionally followed link is the release-owned app/data link.
    for p in (widget_dir,widget_dir/"video-poc",dest):
        qmod.require(not p.is_symlink(),"Unsafe public video directory")
        p.mkdir(mode=0o770,exist_ok=True)
    file=dest/(w+".mp4")
    state_path=Path(os.environ["P2K_VWE_STATE_FILE"])
    with contextlib.ExitStack() as stack:
        stack.enter_context(file_lock(state_path.parent/"state.lock",shared=True))
        release_guard()
        stack.enter_context(file_lock(widget_dir/"config.lock",shared=True))
        current=widget_settings(data,w)
        qmod.require(current==expected_settings and current.get("enabled",True) is True,"Widget settings changed during generation")
        if w=="competition":
            stack.enter_context(file_lock(data/"events-showcase.lock",shared=True))
            qmod.require(expected_selection is not None and selection(data)==expected_selection==info.get("selection"),"Competition selection changed during generation")
        stack.enter_context(file_lock(dest/"publish.lock"))
        qmod.require(not file.is_symlink() and not (dest/"previous.mp4").is_symlink(),"Unsafe public video path")
        if file.exists():
            old=safe_bytes(file)
            if qmod.sha(old)==digest:return {"status":"published","sha256":digest,"at":now,"request_id":j["request_id"],"reused":True}
            # A manual publication made after this request must win.
            if file.stat().st_mtime>=j["created_at"]:
                return {"status":"newer-publication-retained","at":now,"request_id":j["request_id"]}
        else:old=None
        deny=dest/".htaccess"
        qmod.require(not deny.is_symlink(),"Unsafe video protection file")
        if not deny.exists():qmod.atomic(deny,b"Require all denied\n")
        if old is not None:qmod.atomic(dest/"previous.mp4",old)
        qmod.atomic(file,b)
        return {"status":"published","sha256":digest,"at":now,"request_id":j["request_id"],"bytes":len(b)}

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
        row["verify"]={"fingerprint":info["fingerprint"],"phase":info.get("phase"),"request_id":token,
                       "publish":info.get("publish") is True,"selection":info.get("selection"),"settings":info.get("settings"),"release":info.get("release")}
        row["next_check"]=0
        row["last_error"]=None
    else:
        row["last_error"]=j.get("widget_errors",{}).get(w) or j.get("last_error") or j["status"]
        row["verify"]=None
        if j["status"]=="blocked":row["blocked_request"]=token

# Dispatch reconciliation is separate from the active pump. An uncertain
# request never occupies the queue for the extended recovery period.
RECOVERY_INTERVAL=300
RECOVERY_MIN_AGE=1200
RECOVERY_CHECKS=3
RECOVERY_LIMIT=3
RECOVERY_COOLDOWN=3600

def recoverable_dispatch(j):
    return (j.get("status")=="blocked" and not j.get("run_id") and not j.get("staged")
            and not j.get("report") and isinstance(j.get("dispatch_started"),(int,float))
            and j["dispatch_started"]>0
            and (j.get("dispatch_uncertain") is True
                 or j.get("last_error")=="Dispatch uncertain; no automatic redispatch"
                 or str(j.get("last_error","")).startswith(("GitHub API HTTP ","GitHub API transport failure:"))))

def reconcile_dispatch(q,j,now):
    """One bounded, read-only remote check. Never repeat the original POST."""
    r=dict(j.get("dispatch_recovery") or {})
    if r.get("state")=="manual-review" or now<r.get("next_check",0):return j
    if not recoverable_dispatch(j):
        r.update(state="manual-review",error="Original request identity or execution needs operator review.")
        j["dispatch_recovery"]=r;q.save(j);return j
    if now<j["dispatch_started"]:
        r.update(state="manual-review",error="Invalid original dispatch time.")
        j["dispatch_recovery"]=r;q.save(j);return j
    # Search the original ref and whole dispatch time range. A truncated page,
    # API error or missing count is never proof of absence.
    start=datetime.fromtimestamp(max(0,j["dispatch_started"]-120),timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    end=datetime.fromtimestamp(now,timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
    query=urlencode({"branch":qmod.dispatch_ref(j),"event":"workflow_dispatch","head_sha":j["source_head"],
                     "created":start+".."+end,"per_page":100})
    r.update(last_check=now,next_check=now+RECOVERY_INTERVAL)
    try:
        if q.github is None:q.github=pump.connect(q.root)
        remote=q.api("/actions/workflows/"+qmod.WORKFLOW+"/runs?"+query)
        runs=remote.get("workflow_runs")
        if not isinstance(runs,list):raise qmod.Network("Incomplete GitHub run response")
        matches=[x for x in runs if isinstance(x,dict) and x.get("display_title")=="VWE "+j["request_id"]]
        if len(matches)>1:raise qmod.Invalid("Duplicate remote dispatch identities")
        if matches:
            original=dict(j);original["run_id"]=qmod.run_number(matches[0]["id"])
            qmod.require(not any(x["request_id"]!=j["request_id"] and str(x.get("run_id"))==original["run_id"] for x in q.all()),"Run already tracked")
            q.identify_run(original,matches[0],allow_settle=False)
            original.update(status="running",next_at=0,errors=0)
            original.pop("last_error",None)
            r.update(state="run-recovered",run_id=original["run_id"],error=None,recovered_at=now)
            original["dispatch_recovery"]=r;q.save(original);return original
        if type(remote.get("total_count")) is not int or remote["total_count"]!=len(runs) or len(runs)>100:
            raise qmod.Network("Run listing incomplete; absence not established")
        r["successful_absence_checks"]=int(r.get("successful_absence_checks",0))+1
        r.update(state="checking",error=None)
        if r["successful_absence_checks"]>=RECOVERY_CHECKS and now-j["dispatch_started"]>=RECOVERY_MIN_AGE:
            attempts=max([int(x.get("recovery_attempt",0)) for x in j.get("schedule",{}).values()] or [0])
            if attempts>=RECOVERY_LIMIT and not r.get("cooldown_completed"):
                if not r.get("cooldown_until"):
                    r.update(state="cooldown",cooldown_until=now+RECOVERY_COOLDOWN,next_check=now+RECOVERY_COOLDOWN,successful_absence_checks=0)
                else:
                    # Three new successful checks are required after cooldown.
                    r["cooldown_completed"]=True
            if r.get("state")!="cooldown" and (attempts<RECOVERY_LIMIT or r.get("cooldown_completed")):
                r.update(state="absent-confirmed",resolved_at=now,next_check=0,
                         replacement_attempt=1 if r.get("cooldown_completed") else attempts+1)
                j["status"]="failed";j["last_error"]="Original dispatch absent after qualified reconciliation; replacement may use a new request ID."
    except (qmod.Network,OSError) as e:
        r.update(state="deferred",successful_absence_checks=0,error=str(e)[:400])
    except (qmod.Invalid,KeyError,ValueError,TypeError) as e:
        r.update(state="manual-review",error=str(e)[:400])
    j["dispatch_recovery"]=r;q.save(j);return j

def reconcile_scheduled(q,state,cfg,now,allow_remote=True):
    """Reconcile at most one remote request per cycle; recover persisted
    transitions after an interruption, including shared widget requests."""
    rows=state["widgets"];groups={}
    for w in DEFAULTS:
        row=rows.get(w,{})
        if row.get("blocked_request"):
            groups.setdefault(row["blocked_request"],[]).append(w)
    checked=False
    for rid,ws in groups.items():
        try:
            with q.lock():
                j=q.get(rid);r=j.get("dispatch_recovery") or {}
                if (allow_remote and not checked and j["status"]=="blocked"
                    and any(cfg[w]["mode"]=="enabled" or rows[w].get("recovery_requested") for w in ws)
                    and now>=r.get("next_check",0) and r.get("state")!="manual-review"):
                    if recoverable_dispatch(j):checked=True
                    j=reconcile_dispatch(q,j,now);r=j.get("dispatch_recovery") or {}
                    for w in ws:rows[w].pop("recovery_requested",None)
        except (qmod.Network,OSError,KeyError,ValueError) as e:
            for w in ws:rows[w]["recovery"]={"state":"deferred","error":str(e)[:400]}
            continue
        for w in ws:
            row=rows[w]
            if r:row["recovery"]=dict(r)
            if r.get("state")=="run-recovered":
                row.pop("blocked_request",None);row.pop("settled_request",None);row["next_check"]=0
                if j["status"] in qmod.TERMINAL:terminal(row,j,w)
            elif r.get("state")=="absent-confirmed":
                row.pop("blocked_request",None);row["next_check"]=0
                row["recovery_parent"]=rid;row["recovery_attempt"]=r["replacement_attempt"]
    return checked

def schedule(q,budget=20,now=None,reader=None,observe=sources.observe):
    now=time.time() if now is None else now
    start=time.monotonic()
    root=q.root
    with lock(root):
        cfg=config(root)
        state=read(root/"schedule-state.json",{"schema":1,"widgets":{}})
        qmod.require(state.get("schema")==1 and isinstance(state.get("widgets"),dict),"Invalid scheduling state")
        head=trusted(root)
        pub=publication_config(root)
        data=public_data()
        selection_error=None
        try:selected=selection(data)
        except (qmod.Invalid,KeyError,ValueError,TypeError,OSError) as e:
            selected=None;selection_error=str(e)[:400]
        with q.lock():jobs=q.all()
        active=[j for j in jobs if j["status"] in ACTIVE]
        for w in DEFAULTS:
            row=state["widgets"].setdefault(w,{})
            scheduled=[j for j in jobs if isinstance(j.get("schedule"),dict) and w in j["schedule"]]
            if scheduled:
                j=scheduled[-1]
                # Recover the committed job if a crash happened before the
                # scheduler state save. Never launch another bootstrap for it.
                if row.get("last_request")!=j["request_id"] and j["schedule"][w].get("publish") is True:
                    row["publication_bootstrap"]=False
                    if pub[w]:row["auto_publish"]=True
                if row.get("recovery_parent") and j["schedule"][w].get("recovery_of")==row["recovery_parent"]:
                    row.pop("recovery_parent",None)
                    row.pop("recovery_attempt",None)
                row["last_request"]=j["request_id"]
                row["last_attempt"]=j["created_at"]
                row["last_attempt_phase"]=j["schedule"][w].get("phase")
                if j["schedule"][w].get("selection") is not None:row["last_attempt_selection"]=j["schedule"][w]["selection"]
                if j["status"] in qmod.TERMINAL:terminal(row,j,w)
            # Extended recovery never repeats an unresolved POST; the
            # scheduler will use a fresh request only after qualified absence.
            if row.get("mode")!=cfg[w]["mode"] and cfg[w]["mode"]=="observe":
                for key in ("shadow_baseline","shadow_last_attempt","shadow_phase"):row.pop(key,None)
            row["mode"]=cfg[w]["mode"]
            # Publication is independently opted in; enabling it requires a
            # fresh scheduled generation, not promotion of an old preview.
            if row.get("auto_publish",False)!=pub[w]:
                row["auto_publish"]=pub[w];row["next_check"]=0
                row["publication_bootstrap"]=pub[w]
            if w=="competition" and selected is not None:
                prior=row.get("selection_seen")
                if prior is not None and prior["revision"]!=selected["revision"] and prior["digest"]!=selected["digest"]:
                    row["priority_selection"]=selected;row["next_check"]=0
                row["selection_seen"]=selected
            policy_hash=sources.digest(cfg[w])
            if row.get("policy_hash")!=policy_hash:
                row["policy_hash"]=policy_hash;row["next_check"]=0
        reconcile_scheduled(q,state,cfg,now,allow_remote=time.monotonic()-start<max(0,budget-2))
        # A recovered run may now own the queue.
        with q.lock():jobs=q.all()
        active=[j for j in jobs if j["status"] in ACTIVE]
        due=[w for w in DEFAULTS if cfg[w]["mode"]!="off" and
             now>=state["widgets"][w].get("next_check",0)
             and not any(w in j["widgets"] for j in active)]
        due.sort(key=lambda w:(not bool(state["widgets"][w].get("priority_selection")),state["widgets"][w].get("next_check",0)))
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
                if w=="competition" and selection_error:raise sources.SourceError("Competition configuration: "+selection_error)
                if w=="competition" and pub[w] and p["mode"]=="enabled" and data is not None and selected is None:
                    raise sources.SourceError("Saved Competition selection unavailable")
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
                    current_settings=widget_settings(data,w) if data is not None else None
                    if verify:
                        # Old 5B jobs may establish a staging baseline but
                        # cannot be automatically published.
                        stable=fp==verify["fingerprint"] and (verify.get("selection") is None or verify["selection"]==selected)
                        if verify.get("settings") is not None:stable=stable and verify["settings"]==current_settings
                        if stable:
                            row["baseline"]=fp;row["baseline_phase"]=verify.get("phase")
                        row["verification"]="stable" if stable else "changed-during-generation"
                        if verify.get("publish"):
                            if not stable:
                                row["publication"]={"status":"superseded","request_id":verify.get("request_id"),"at":now}
                            elif pub[w] and p["mode"]=="enabled" and verify.get("release")==os.environ.get("P2K_VWE_PUBLIC_RELEASE"):
                                try:
                                    job=q.get(verify["request_id"])
                                    row["publication"]=publish(q,job,w,data,selected,current_settings,now)
                                except (qmod.Network,OSError) as e:
                                    row["publication"]={"status":"retry","error":str(e)[:400],"request_id":verify["request_id"],"at":now}
                                    row["next_check"]=now+60
                                    state["activity"]["done"]+=1;save()
                                    continue
                                except (qmod.Invalid,KeyError,ValueError,TypeError) as e:
                                    row["publication"]={"status":"rejected","error":str(e)[:400],"request_id":verify["request_id"],"at":now}
                                    row["publication_bootstrap"]=False
                                    row.pop("baseline",None)
                                    row["verification"]="publication-rejected"
                            else:
                                row["publication"]={"status":"disabled-or-release-changed","request_id":verify.get("request_id"),"at":now}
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
                    priority=(w=="competition" and row.get("priority_selection") is not None
                              and row.get("priority_selection")!=row.get("last_attempt_selection"))
                    bootstrap=bool(row.get("publication_bootstrap")) and pub[w] and p["mode"]=="enabled"
                    # Administrative selection changes bypass the ordinary
                    # cooldown once; failures still respect the normal gap.
                    recovery_pending=bool(row.get("recovery_parent")) and p["mode"]=="enabled"
                    can_generate=age>=p["min_minutes"]*60 or phase_change or priority or bootstrap or recovery_pending
                    if row.get("blocked_request"):
                        recovery_state=row.get("recovery",{}).get("state")
                        row["decision"]="blocked-dispatch-review" if recovery_state not in ("checking","deferred","cooldown") else "dispatch-recovery-"+recovery_state
                    elif not changed and not refresh and not priority and not bootstrap and not recovery_pending:
                        row["decision"]="unchanged"
                    elif not can_generate:
                        row["decision"]="cooldown"
                        row["next_check"]=min(row["next_check"],last_attempt+p["min_minutes"]*60)
                    else:
                        reason="dispatch-recovery" if recovery_pending else "administrative-selection-change" if priority else "publication-initial" if bootstrap else "arena-phase-transition" if phase_change else "initial" if not baseline else "content-changed" if changed else "maximum-refresh"
                        row["decision"]="would-generate:"+reason if p["mode"]=="observe" else "due:"+reason
                        if p["mode"]=="enabled":ready[w]={"fingerprint":fp,"phase":obs.get("phase"),"reason":reason,
                            "publish":pub[w],"selection":selected if w=="competition" else None,"settings":current_settings,
                            "release":os.environ.get("P2K_VWE_PUBLIC_RELEASE")}
                        if p["mode"]=="enabled" and recovery_pending:
                            ready[w].update(recovery_of=row["recovery_parent"],recovery_attempt=row["recovery_attempt"])
                        if p["mode"]!="enabled":
                            row.update(shadow_baseline=fp,shadow_last_attempt=now,shadow_phase=obs.get("phase"))
                            row.pop("priority_selection",None)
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
                            row["publication_bootstrap"]=False
                            if ready[w].get("recovery_of"):
                                row.pop("recovery_parent",None);row.pop("recovery_attempt",None)
                            row.pop("priority_selection",None)
                            if ready[w].get("selection") is not None:row["last_attempt_selection"]=ready[w]["selection"]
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


# Retention is intentionally part of this manifest-verified worker: no extra
# executable, cron, configuration migration or GitHub permission is required.
RETENTION={"latest_per_widget":3,"stage_hours":24,"history_days":90,"interval_seconds":86400}
RETENTION_FILE="retention-state.json"
STAGE_NAMES={
    "club-progress":set(),
    "trophy-spotlight":{"trophy-1.png","trophy-2.png","trophy-3.png"},
    "hall-of-fame":{"hall-of-fame.png"},
    "competition":{"competition-league.png","competition-friendly.png"}}

class RetentionBudget(Exception):pass

def retention_state(root):
    s=read(root/RETENTION_FILE,{"schema":1,"next_at":0})
    qmod.require(s.get("schema")==1,"Invalid retention state")
    return s

def retained_files(q,j,w):
    """Recognize only expected private, flat staging paths; refuse symlinks."""
    rid=qmod.request_id(j["request_id"])
    path=q.stage/rid/w
    qmod.require(not (q.stage/rid).is_symlink() and not path.is_symlink(),"Unsafe staging path")
    if not path.exists():return path,[]
    qmod.require(path.is_dir(),"Unexpected staging entry")
    allowed=STAGE_NAMES[w]|{"manifest.json",w+".mp4",w+".json"}
    files=list(path.iterdir())
    qmod.require(all(p.name in allowed and not p.is_symlink() and p.is_file() for p in files),"Unrecognized staging files")
    return path,files

def retention_protections(jobs,schedule_state):
    """Keep the original job schema and the scheduler's latest terminal records."""
    history=set();whole=set();stages=set()
    rows=schedule_state.get("widgets",{})
    qmod.require(isinstance(rows,dict),"Invalid scheduler state")
    for j in jobs:
        rid=qmod.request_id(j["request_id"])
        qmod.require(j.get("status") in ACTIVE|qmod.TERMINAL and isinstance(j.get("staged"),dict)
                     and set(j["staged"])<=set(DEFAULTS),"Invalid job in retention inventory")
        if j["status"] in ACTIVE or j["status"]=="blocked":
            whole.add(rid)
            for info in (j.get("schedule") or {}).values():
                if info.get("recovery_of"):history.add(qmod.request_id(info["recovery_of"]))
    for w in DEFAULTS:
        row=rows.get(w,{})
        qmod.require(isinstance(row,dict),"Invalid scheduler row")
        for key in ("last_request","settled_request","blocked_request","recovery_parent"):
            if row.get(key):history.add(qmod.request_id(row[key]))
        if row.get("blocked_request"):whole.add(row["blocked_request"])
        verify=row.get("verify")
        if verify:
            rid=verify.get("request_id") or row.get("settled_request") or row.get("last_request")
            qmod.require(bool(rid),"Publication verification has no job identity")
            whole.add(qmod.request_id(rid))
        publication=row.get("publication")
        if isinstance(publication,dict) and publication.get("request_id"):
            rid=qmod.request_id(publication["request_id"])
            history.add(rid)
            if publication.get("status")=="retry":whole.add(rid)
        scheduled=[j for j in jobs if w in (j.get("schedule") or {})]
        if scheduled:
            latest=scheduled[-1];rid=latest["request_id"]
            history.add(rid)
            # If retention runs before terminal reconciliation, preserve its
            # artifact even if it is older than the ordinary preview window.
            if row.get("settled_request")!=rid:whole.add(rid)
        qualified=[j for j in jobs if w in j["staged"]]
        for j in qualified[-RETENTION["latest_per_widget"]:]:
            rid=j["request_id"];history.add(rid);stages.add((rid,w))
    return history|whole,whole,stages

def retention_inventory(q,data,deadline):
    """Measure logical bytes, never follow links or inspect unrelated data."""
    def check():
        if time.monotonic()>=deadline:raise RetentionBudget()
    stats={"staged_bytes":0,"mp4_bytes":0,"png_bytes":0,"metadata_bytes":0,"staged_files":0,
           "history_bytes":0,"history_files":0,"published_bytes":0,"previous_bytes":0,"unsafe_entries":0}
    # Include unknown/orphan regular files in totals, but do not follow links.
    for directory,dirs,files in os.walk(q.stage,followlinks=False):
        check()
        parent=Path(directory)
        for name in list(dirs):
            if (parent/name).is_symlink():dirs.remove(name);stats["unsafe_entries"]+=1
        for name in files:
            check();p=parent/name
            if p.is_symlink() or not p.is_file():stats["unsafe_entries"]+=1;continue
            n=p.stat().st_size
            stats["staged_bytes"]+=n;stats["staged_files"]+=1
            key="mp4_bytes" if p.suffix==".mp4" else "png_bytes" if p.suffix==".png" else "metadata_bytes"
            stats[key]+=n
    for p in q.jobs.glob("*.json"):
        check()
        if p.is_symlink() or not p.is_file():stats["unsafe_entries"]+=1;continue
        stats["history_bytes"]+=p.stat().st_size;stats["history_files"]+=1
    if data is not None:
        for w in DEFAULTS:
            check()
            base=data/"widgets/video-poc";d=base if w=="club-progress" else base/w
            if any(p.is_symlink() for p in (data/"widgets",base,d)):stats["unsafe_entries"]+=1;continue
            for name,key in ((w+".mp4","published_bytes"),("previous.mp4","previous_bytes")):
                p=d/name
                if p.is_symlink():stats["unsafe_entries"]+=1
                elif p.is_file():stats[key]+=p.stat().st_size
    return stats

def maintain_retention(q,now=None,budget=8,max_removals=100):
    """One bounded maintenance slice. Never expire active or referenced work.

    The scheduler and queue locks protect publication/retries, and the same
    shared Release Control lock prevents cleanup from a demoted release.
    Only known staged widget directories and expired job JSONs may be removed.
    Orphans, unknown files, and unresolved blocked jobs remain untouched.
    """
    now=time.time() if now is None else now
    deadline=time.monotonic()+budget
    root=q.root
    state=retention_state(root)
    if now<state.get("next_at",0):return state
    if not os.environ.get("P2K_VWE_RELEASE_MARKER"):return state
    data=public_data()
    release_path=Path(os.environ["P2K_VWE_STATE_FILE"])
    with lock(root),q.lock(),file_lock(release_path.parent/"state.lock",shared=True):
        release_guard()
        # Validate all job records and scheduler references before any deletion.
        for p in q.jobs.glob("*.json"):
            qmod.require(not p.is_symlink() and p.is_file() and p.stat().st_size<=2_000_000,"Unsafe queue history")
        jobs=q.all()
        if any(j["status"] in ACTIVE for j in jobs):return state
        schedule_state=read(root/"schedule-state.json",{"schema":1,"widgets":{}})
        qmod.require(schedule_state.get("schema")==1,"Invalid scheduler state")
        refs,whole,stages=retention_protections(jobs,schedule_state)
        if state.get("status")!="running":
            state={"schema":1,"status":"running","started_at":now,"next_at":0,
                   "removed_stage_groups":0,"removed_history":0,"reclaimed_bytes":0,
                   "previous_completed":state.get("last_completed"),"before":None}
        if state.get("before") is None and not state.get("before_unavailable"):
            try:state["before"]=retention_inventory(q,data,deadline)
            except RetentionBudget:
                # A slow first inventory must not prevent subsequent cleanup.
                state["before_unavailable"]=True;state["next_at"]=now+60
                qmod.put(root/RETENTION_FILE,state);return state
        qmod.put(root/RETENTION_FILE,state)
        removals=0;deferred=False;warnings=[]
        stage_ids={p.name for p in q.stage.iterdir()}
        stage_cut=now-RETENTION["stage_hours"]*3600
        history_cut=now-RETENTION["history_days"]*86400
        # The newest three per widget are always kept; all other staged
        # payloads may expire only after a full 24 hours since job completion.
        for j in jobs:
            if time.monotonic()>=deadline or removals>=max_removals:deferred=True;break
            rid=j["request_id"]
            age=max(j["created_at"],j.get("updated_at",j["created_at"]))
            if rid not in stage_ids or rid in whole or age>=stage_cut:continue
            for w in j["staged"]:
                if time.monotonic()>=deadline or removals>=max_removals:deferred=True;break
                if (rid,w) in stages:continue
                try:
                    path,files=retained_files(q,j,w)
                    if not path.exists():continue
                    # Count bytes actually unlinked. Interrupted cleanups are
                    # safe to resume, since generation outcome stays immutable.
                    for p in files:
                        n=p.stat().st_size;p.unlink()
                        state["reclaimed_bytes"]+=n
                    path.rmdir()
                    parent=path.parent
                    if not any(parent.iterdir()):
                        parent.rmdir();stage_ids.discard(rid)
                    state["removed_stage_groups"]+=1;removals+=1
                    qmod.put(root/RETENTION_FILE,state)
                except (qmod.Invalid,OSError) as e:
                    if len(warnings)<10:warnings.append(str(e)[:180])
        # Preserve referenced histories, jobs with still-existing artifacts,
        # and both sides of any retry lineage that crosses the retention cutoff.
        if not deferred:
            keep=set(refs)
            for j in jobs:
                rid=j["request_id"];path=q.stage/rid
                age=max(j["created_at"],j.get("updated_at",j["created_at"]))
                if age>=history_cut or rid in stage_ids:keep.add(rid)
            links=[(j["request_id"],qmod.request_id(j["retry_of"])) for j in jobs if j.get("retry_of")]
            changed=True
            while changed:
                if time.monotonic()>=deadline:deferred=True;break
                changed=False
                for a,b in links:
                    if (a in keep or b in keep) and not (a in keep and b in keep):
                        keep.update((a,b));changed=True
            # Delete parents before children. If interrupted, no retained
            # parent can become spuriously eligible for another retry merely
            # because its child was expired first. Protected chains stay whole.
            if not deferred:
                for j in jobs:
                    if time.monotonic()>=deadline or removals>=max_removals:deferred=True;break
                    rid=j["request_id"]
                    if rid in keep:continue
                    path=q.jobs/(rid+".json")
                    try:
                        # If a parent could not be deleted, retain its child.
                        # A missing parent after an interrupted pass is safe.
                        parent=j.get("retry_of")
                        if parent and (q.jobs/(qmod.request_id(parent)+".json")).exists():continue
                        n=path.stat().st_size;path.unlink()
                        state["reclaimed_bytes"]+=n;state["removed_history"]+=1;removals+=1
                        qmod.put(root/RETENTION_FILE,state)
                    except OSError as e:
                        if len(warnings)<10:warnings.append(str(e)[:180])
        state["warnings"]=warnings
        try:
            state["storage"]=retention_inventory(q,data,deadline)
            state["measured_at"]=time.time()
        except RetentionBudget:deferred=True
        if deferred:
            state["status"]="running";state["next_at"]=now+60
        else:
            state["status"]="complete";state["last_completed"]=now
            state["next_at"]=now+RETENTION["interval_seconds"]
        qmod.put(root/RETENTION_FILE,state)
        print("RETENTION",state["status"],"staged removed",state["removed_stage_groups"],
              "history removed",state["removed_history"],"bytes reclaimed",state["reclaimed_bytes"],flush=True)
        return state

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
        elif not request and os.environ.get("P2K_VWE_RELEASE_MARKER") and time.monotonic()-start<32:
            try:maintain_retention(q,budget=min(8,40-(time.monotonic()-start)))
            except (qmod.Invalid,qmod.Network,OSError,KeyError,ValueError,TypeError) as e:
                # Never let storage maintenance interrupt generation or publication.
                print("RETENTION deferred:",str(e)[:400],flush=True)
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
