#!/usr/bin/env python3
"""VWE private IONOS staging queue. No publication or scheduling in this increment."""
import argparse
import contextlib
import fcntl
import hashlib
import io
import json
import os
from pathlib import Path
import re
import stat
import tempfile
import time
import uuid
import zipfile
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, build_opener, HTTPRedirectHandler

BASE = "https://api.github.com/repos/Ximoon1982/PromoteToKing"
BRANCH = "feature/club-progress-video-poc"
WORKFLOW = "p2k-vwe.yml"
RENDER_PREFIX = "vwe-render/"
WIDGETS = {"club-progress": (520,580), "trophy-spotlight": (520,760),
           "hall-of-fame": (520,1020), "competition": (520,1280),
           "team-france-events": (520,None), "tgp-events": (520,None), "team-france-leaderboards": (520,None)}
STANDALONE = {"team-france-events","tgp-events","team-france-leaderboards"}
COLOR = {"color_space":"bt709","color_primaries":"bt709","color_transfer":"bt709","color_range":"tv"}

def dimensions(w,width,height):
    if w in STANDALONE:
        return type(width) is int and type(height) is int and width==520 and 100<=height<=2500 and height%2==0
    return (width,height)==WIDGETS[w]
MAX = 10_000_000
TERMINAL = {"ready","partial_failure","failed","blocked"}
ACTIVE = {"dispatching","running","collecting"}

class Invalid(ValueError): pass
class Network(RuntimeError): pass
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None

def require(condition, message):
    if not condition: raise Invalid(message)

def sha(b): return hashlib.sha256(b).hexdigest()
def json_bytes(b): return json.loads(b.decode("utf-8"))
def json_text(x): return json.dumps(x,ensure_ascii=False,indent=2,allow_nan=False)+"\n"
def atomic(path,b):
    with tempfile.NamedTemporaryFile(dir=path.parent,prefix=".tmp-",delete=False) as f:
        name=f.name
        try:
            f.write(b); f.flush(); os.fsync(f.fileno())
            f.close(); os.replace(name,path)
        finally:
            if os.path.exists(name): os.unlink(name)
def put(path,x): atomic(path,json_text(x).encode("utf-8"))
def load(path): return json_bytes(path.read_bytes())
def widgets(raw):
    a=list(WIDGETS) if raw=="all" else raw.split(",")
    require(bool(a) and len(a)==len(set(a)) and all(w in WIDGETS for w in a),"Invalid widgets")
    return a
def revision(s):
    require(isinstance(s,str) and bool(re.fullmatch(r"[a-f0-9]{40}",s)),"Expected full source SHA")
    return s
def dispatch_ref(j):
    ref=j.get("dispatch_ref",BRANCH)
    require(ref==BRANCH or ref==RENDER_PREFIX+revision(j["source_head"]),"Invalid rendering ref")
    return ref
def request_id(s):
    require(isinstance(s,str) and bool(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,95}",s)),"Invalid request ID")
    return s
def run_number(s):
    require(str(s).isdigit() and 0<int(s)<10**20,"Invalid run ID")
    return str(int(s))

class GitHub:
    def __init__(self, token):
        require(bool(re.fullmatch(r"github_pat_[A-Za-z0-9_]+",token)),"Invalid token format")
        self.headers={"Authorization":"Bearer "+token,"Accept":"application/vnd.github+json",
                      "X-GitHub-Api-Version":"2022-11-28","User-Agent":"P2K-VWE-Queue"}
        self.opener=build_opener(NoRedirect())
    def api(self,path,payload=None):
        require(path.startswith("/actions/"),"Invalid GitHub API path")
        h=self.headers.copy()
        b=None
        if payload is not None:
            b=json_text(payload).encode();h["Content-Type"]="application/json"
        try:
            with self.opener.open(Request(BASE+path,data=b,headers=h),timeout=15) as r:
                body=r.read(MAX+1)
                require(len(body)<=MAX,"Oversized GitHub API response")
                return json_bytes(body) if body else {}
        except HTTPError as e: raise Network("GitHub API HTTP "+str(e.code)) from None
        except (URLError,TimeoutError,OSError) as e: raise Network("GitHub API transport failure: "+type(e).__name__) from None
    def download(self,a):
        require(0<int(a["size_in_bytes"])<=MAX and not a.get("expired"),"Invalid artifact size or expiration")
        path="/actions/artifacts/"+run_number(a["id"])+"/zip"
        try:
            with self.opener.open(Request(BASE+path,headers=self.headers),timeout=15) as r:
                b=r.read(MAX+1)
        except HTTPError as e:
            if e.code not in (301,302,303,307,308): raise Network("Artifact HTTP "+str(e.code)) from None
            url=e.headers.get("Location","")
            p=urlsplit(url)
            require(p.scheme=="https" and bool(p.hostname) and p.username is None and p.password is None,"Unsafe artifact redirect")
            # No authorization header is forwarded to the signed storage URL.
            try:
                with self.opener.open(Request(url,headers={"User-Agent":"P2K-VWE-Queue"}),timeout=20) as r:
                    b=r.read(MAX+1)
            except HTTPError as ex: raise Network("Storage HTTP "+str(ex.code)) from None
            except (URLError,TimeoutError,OSError): raise Network("Storage transport failure") from None
        except (URLError,TimeoutError,OSError): raise Network("Artifact transport failure") from None
        require(0<len(b)<=MAX and len(b)==int(a["size_in_bytes"]),"Artifact ZIP size mismatch")
        if a.get("digest"): require(a["digest"]=="sha256:"+sha(b),"Artifact ZIP digest mismatch")
        return b

def archive(raw):
    require(0<len(raw)<=MAX,"Invalid ZIP size")
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        infos=z.infolist()
        require(1<=len(infos)<=12 and sum(i.file_size for i in infos)<=MAX,"ZIP expansion limit")
        result={}
        for i in infos:
            n=i.filename
            require(bool(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,100}",n)) and n not in result,
                    "Unsafe or duplicate ZIP entry")
            require(not i.is_dir() and not stat.S_ISLNK(i.external_attr>>16) and not (i.flag_bits&1)
                    and i.file_size<=2_000_000,"Unsupported ZIP entry")
            result[n]=z.read(i)
        return result

def identity(obj,job):
    required={"schema":1,"request_id":job["request_id"],"source_head":job["source_head"],
              "run_id":job["run_id"],"run_attempt":job["run_attempt"]}
    require(all(obj.get(k)==v for k,v in required.items()),"Artifact identity mismatch")

def parse_report(raw,job):
    files=archive(raw)
    require(set(files)=={"report.json"},"Unexpected report contents")
    report=json_bytes(files["report.json"]);identity(report,job)
    require(report.get("requested_widgets")==job["widgets"] and set(report.get("results",{}))==set(job["widgets"]),
            "Report selection mismatch")
    require(bool(report.get("finished_at_utc")),"Incomplete report")
    for w,r in report["results"].items():
        require(r.get("status") in ("qualified","failed"),"Invalid widget result")
        if r["status"]=="qualified":
            require(r.get("artifact")==f"vwe-{w}-{job['run_attempt']}","Report artifact name mismatch")
    complete=all(r["status"]=="qualified" for r in report["results"].values())
    require(report.get("status")==("qualified" if complete else "partial_failure"),"Report status mismatch")
    require((job["conclusion"]=="success")==complete,"Workflow/report conclusion mismatch")
    return report

def faststart(b):
    pos=0;seen={}
    require(32<=len(b)<=2_000_000,"Invalid MP4 size")
    while pos<len(b):
        require(pos+8<=len(b),"Truncated MP4")
        n=int.from_bytes(b[pos:pos+4],"big");tag=b[pos+4:pos+8]
        require(8<=n<=len(b)-pos,"Invalid MP4 box")
        require(pos!=0 or (tag==b"ftyp" and n>=16),"Missing MP4 file type")
        if tag in (b"ftyp",b"moov",b"mdat"):
            require(tag not in seen,"Duplicate MP4 box");seen[tag]=pos
        pos+=n
    require(all(k in seen for k in (b"ftyp",b"moov",b"mdat")) and seen[b"moov"]<seen[b"mdat"],"Not a fast-start MP4")

def validate_widget(raw,job,w):
    files=archive(raw)
    require("manifest.json" in files,"Missing manifest")
    m=json_bytes(files["manifest.json"]);identity(m,job)
    require(m.get("widget")==w and m.get("status")=="qualified","Widget identity mismatch")
    required={w+".mp4",w+".json"}
    previews={"club-progress":set(),"trophy-spotlight":{"trophy-1.png","trophy-2.png","trophy-3.png"},
              "hall-of-fame":{"hall-of-fame.png"},"competition":{"competition-league.png","competition-friendly.png"},
              **{name:{name+".png"} for name in STANDALONE}}[w]
    listed=m["files"];names=[x["name"] for x in listed]
    require(len(names)==len(set(names)) and set(names)==set(files)-{"manifest.json"}
            and required<=set(names)<=required|previews,"Manifest file set mismatch")
    for x in listed:
        b=files[x["name"]]
        require(x["bytes"]==len(b) and x["sha256"]==sha(b),"Manifest file checksum mismatch: "+x["name"])
    video=m["video"];b=files[w+".mp4"];faststart(b)
    require(video==job["report"]["results"][w]["video"],"Manifest/report video mismatch")
    require(video["bytes"]==len(b) and video["sha256"]==sha(b)
            and dimensions(w,video["width"],video["height"]) and video["codec"]=="h264" and video["fps"]==25
            and 0<float(video["duration_seconds"])<=15.1,"Invalid qualified video properties")
    if w=="hall-of-fame": require(abs(float(video["duration_seconds"])-2)<.05,"Invalid Hall duration")
    meta=json_bytes(files[w+".json"])
    require(meta.get("bytes")==len(b) and bool(meta.get("generated_at_utc")),"Invalid renderer metadata")
    if w=="competition": require(meta.get("complete_match_details") is True,"Incomplete competition data")
    if w in STANDALONE:
        expected="public standings API" if w=="team-france-leaderboards" else "public video snapshot API"
        require(meta.get("source")==expected and all(video.get(k)==v and meta.get(k)==v for k,v in COLOR.items()),"Standalone source or color profile mismatch")
        require(1.96<=float(video["duration_seconds"])<=15.1 and all(meta.get(k)==video[k] for k in ("width","height","duration_seconds")),"Standalone video metadata mismatch")
        require(bool(re.fullmatch(r"[a-f0-9]{64}",str(meta.get("source_projection_sha256","")))),"Missing standalone source projection identity")
        if w!="team-france-leaderboards":require(meta.get("video_source_version")==1 and type(meta.get("selection_revision")) is int and meta["selection_revision"]>=0,"Unqualified standalone event snapshot")
        require(meta.get("layout",{}).get("overflow") is False and meta.get("layout",{}).get("clipped")==[],"Standalone layout not qualified")
    return files

class Queue:
    def __init__(self,root,github=None):
        self.root=root
        self.jobs=root/"jobs";self.stage=root/"staged"
        for p in (root,self.jobs,self.stage):
            require(not p.is_symlink(),"Unsafe queue directory")
            p.mkdir(mode=0o700,parents=True,exist_ok=True)
            require(p.is_dir() and p.stat().st_uid==os.getuid() and not (p.stat().st_mode&0o077),"Queue directory must be private")
        self.github=github
    @contextlib.contextmanager
    def lock(self):
        with (self.root/"queue.lock").open("a") as f:
            try: fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError: raise Network("Queue busy; no changes made") from None
            yield
    def save(self,j):
        j["updated_at"]=time.time()
        put(self.jobs/(request_id(j["request_id"])+".json"),j)
    def get(self,r): return load(self.jobs/(request_id(r)+".json"))
    def all(self):
        return sorted([load(p) for p in self.jobs.glob("*.json")],key=lambda j:j["created_at"])
    def create(self,ws,head,r=None,run=None,parent=None,attempt=1,schedule=None,render_ref=None):
        r=request_id(r or uuid.uuid4().hex)
        require(not (self.jobs/(r+".json")).exists(),"Duplicate request ID")
        require(run is None or all(j.get("run_id")!=str(run) for j in self.all()),"Run already tracked")
        j={"schema":1,"request_id":r,"widgets":ws,"source_head":revision(head),
           "status":"running" if run else "queued","run_id":run_number(run) if run else None,
           "run_attempt":None,"created_at":time.time(),"next_at":0,"errors":0,
           "staged":{},"widget_errors":{},"attempt":attempt,"retry_of":parent}
        if render_ref is not None:
            j["dispatch_ref"]=render_ref;dispatch_ref(j)
        if schedule is not None:
            require(isinstance(schedule,dict) and set(schedule)==set(ws),"Invalid scheduling metadata")
            j["schedule"]=schedule
        self.save(j);return j
    def api(self,path,payload=None): return self.github.api(path,payload)
    def identify_run(self,j,r,allow_settle=True):
        expected={"id":j["run_id"],"head_sha":j["source_head"],"head_branch":dispatch_ref(j),
                  "event":"workflow_dispatch","display_title":"VWE "+j["request_id"],
                  "path":".github/workflows/"+WORKFLOW}
        observed={k:r.get(k) for k in expected}
        observed["id"]=str(observed["id"])
        observed["path"]=str(observed["path"] or "").split("@")[0]
        mismatches=[k for k in expected if observed[k]!=expected[k]]
        if not str(r.get("run_attempt","")).isdigit() or int(r.get("run_attempt") or 0)<=0:
            mismatches.append("run_attempt")
        if mismatches:
            details=", ".join(k+"="+repr(observed.get(k,r.get(k)))[:160] for k in mismatches)
            message="Unexpected GitHub run identity ("+details+")"
            # GitHub can expose incomplete run fields just after dispatch. Only
            # retry reads for an unverified, recently dispatched run. Never
            # accept a mismatch or permit artifacts before exact verification.
            age=time.time()-j.get("dispatch_started",0)
            settling=(allow_settle and j.get("run_attempt") is None
                      and 0<=age<120 and observed["id"]==expected["id"]
                      and observed["head_sha"] in (None,"",expected["head_sha"]))
            if settling:
                raise Network("Waiting for GitHub run identity: "+details)
            raise Invalid(message)
        a=run_number(r["run_attempt"])
        require(j["run_attempt"] in (None,a),"Run attempt changed")
        j["run_attempt"]=a
    def select_artifact(self,j,name):
        result=self.api(f"/actions/runs/{j['run_id']}/artifacts?per_page=100")
        require(result.get("total_count",0)<=100,"Too many artifacts")
        found=[a for a in result["artifacts"] if a["name"]==name and not a["expired"]]
        if len(found)==0: raise Network("Expected artifact not available: "+name)
        require(len(found)==1,"Ambiguous artifact")
        return found[0]
    def stage_widget(self,j,w,files):
        dest=self.stage/j["request_id"];dest.mkdir(mode=0o700,exist_ok=True)
        target=dest/w
        # A crash after rename and before saving the job can be recovered idempotently.
        if target.exists():
            require(not target.is_symlink() and set(p.name for p in target.iterdir())==set(files)
                    and all(not (target/n).is_symlink() and (target/n).read_bytes()==b for n,b in files.items()),
                    "Existing staging directory differs")
        else:
            tmp=Path(tempfile.mkdtemp(prefix=".stage-",dir=dest))
            try:
                for n,b in files.items(): atomic(tmp/n,b)
                tmp.rename(target)
            finally:
                if tmp.exists():
                    for p in tmp.iterdir(): p.unlink()
                    tmp.rmdir()
        j["staged"][w]={"path":str(target/(w+".mp4")),"sha256":sha(files[w+".mp4"]),
                        "bytes":len(files[w+".mp4"])}
    def finish(self,j):
        if len(j["staged"])==len(j["widgets"]): j["status"]="ready"
        elif j["staged"]: j["status"]="partial_failure"
        else: j["status"]="failed"
    def advance(self,j):
        s=j["status"]
        if s=="queued":
            # The legacy UI does not store a ref. A migration adapter may pin
            # a new legacy job only when its original expected SHA matches.
            compat=os.environ.get("P2K_VWE_LEGACY_HEAD","")
            if "dispatch_ref" not in j and compat:
                require(j["source_head"]==compat,"Legacy request revision differs from pinned renderer; review and retry")
                j["dispatch_ref"]=RENDER_PREFIX+revision(compat)
            ref=dispatch_ref(j)
            j["status"]="dispatching";j["dispatch_started"]=time.time();self.save(j)
            # Never repeat a POST on ambiguous response or interruption.
            r=self.api("/actions/workflows/"+WORKFLOW+"/dispatches",
                       {"ref":ref,"return_run_details":True,"inputs":{"widgets":",".join(j["widgets"]),"request_id":j["request_id"]}})
            j["run_id"]=run_number(r["workflow_run_id"]);j["status"]="running"
            # Avoid reading the newly created run before its metadata settles.
            j["next_at"]=time.time()+20
        elif s=="dispatching":
            q=urlencode({"branch":dispatch_ref(j),"event":"workflow_dispatch","per_page":100})
            r=self.api("/actions/workflows/"+WORKFLOW+"/runs?"+q)
            matches=[x for x in r["workflow_runs"] if x.get("display_title")=="VWE "+j["request_id"]]
            require(len(matches)<=1,"Duplicate remote dispatch")
            if matches:
                j["run_id"]=run_number(matches[0]["id"]);self.identify_run(j,matches[0]);j["status"]="running"
            elif time.time()-j["dispatch_started"]>600:
                j["status"]="blocked";j["last_error"]="Dispatch uncertain; no automatic redispatch";j["dispatch_uncertain"]=True
            else: j["next_at"]=time.time()+30
        elif s=="running":
            r=self.api("/actions/runs/"+j["run_id"]);self.identify_run(j,r)
            j["remote_status"]=r["status"]
            if r["status"]=="completed":
                j["conclusion"]=r["conclusion"]
                if r["conclusion"] in ("success","failure"): j["status"]="collecting"
                else: j["status"]="failed";j["last_error"]="Workflow "+str(r["conclusion"])
            elif time.time()-j["created_at"]>7200:
                j["status"]="blocked";j["last_error"]="Remote execution exceeded two hours"
            else: j["next_at"]=time.time()+20
        elif s=="collecting":
            if "report" not in j:
                a=self.select_artifact(j,"vwe-report-"+j["run_attempt"])
                j["report"]=parse_report(self.github.download(a),j)
                for w,r in j["report"]["results"].items():
                    if r["status"]=="failed": j["widget_errors"][w]=str(r.get("error","Renderer failed"))[:1000]
            else:
                pending=[w for w in j["widgets"] if w not in j["staged"] and w not in j["widget_errors"]]
                if pending:
                    w=pending[0]
                    try:
                        a=self.select_artifact(j,j["report"]["results"][w]["artifact"])
                        files=validate_widget(self.github.download(a),j,w)
                        self.stage_widget(j,w,files)
                    except (Invalid,KeyError,TypeError,ValueError,zipfile.BadZipFile) as e:
                        j["widget_errors"][w]="Artifact rejected: "+str(e)[:800]
                if all(w in j["staged"] or w in j["widget_errors"] for w in j["widgets"]): self.finish(j)
        else: raise Invalid("Invalid queue state")
    def tick(self):
        jobs=self.all()
        active=[j for j in jobs if j["status"] in ACTIVE]
        queued=[j for j in jobs if j["status"]=="queued"]
        candidates=active or queued
        if not candidates: return None
        j=candidates[0]
        if j["next_at"]>time.time(): return j
        j["next_at"]=0
        try:
            self.advance(j);j["errors"]=0
        except (Network,OSError) as e:
            j["errors"]+=1;j["last_error"]=str(e)[:800]
            j["next_at"]=time.time()+min(300,15*2**min(j["errors"],4))
            if j["errors"]>=5:
                if j["status"]=="dispatching":
                    j["status"]="blocked"
                    if not j.get("run_id"):j["dispatch_uncertain"]=True
                elif j["status"]=="collecting" and "report" in j:
                    p=[w for w in j["widgets"] if w not in j["staged"] and w not in j["widget_errors"]]
                    if p: j["widget_errors"][p[0]]=j["last_error"];j["errors"]=0
                    if all(w in j["staged"] or w in j["widget_errors"] for w in j["widgets"]): self.finish(j)
                else: j["status"]="blocked" if j["status"]=="running" else "failed"
        except (Invalid,KeyError,TypeError,ValueError,zipfile.BadZipFile) as e:
            j["last_error"]="Validation failed: "+str(e)[:800]
            j["status"]="blocked" if j["status"]=="dispatching" else ("partial_failure" if j["staged"] else "failed")
        self.save(j);return j

def view(j):
    print(f"{j['request_id']} | {j['status']} | staged {len(j['staged'])}/{len(j['widgets'])} | run {j['run_id'] or '-'} | {','.join(j['widgets'])}")
    for w,x in j["staged"].items(): print(f"  PASS {w}: {x['bytes']} bytes {x['path']}")
    for w,e in j["widget_errors"].items(): print(f"  FAIL {w}: {e}")
    if j.get("last_error"): print("  Last error:",j["last_error"])
    if j["status"] not in TERMINAL and j["next_at"]>time.time(): print("  Next eligible check in",int(j["next_at"]-time.time()),"s")

def main():
    os.umask(0o077)
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root",type=Path,default=Path.home()/".p2k/vwe-github")
    sub=parser.add_subparsers(dest="cmd",required=True)
    p=sub.add_parser("enqueue");p.add_argument("--widgets",required=True);p.add_argument("--source-head",required=True)
    p=sub.add_parser("adopt");p.add_argument("dispatch_json",type=Path);p.add_argument("--source-head",required=True)
    p=sub.add_parser("retry");p.add_argument("request_id");p.add_argument("--source-head",required=True)
    sub.add_parser("tick");sub.add_parser("status")
    args=parser.parse_args()
    q=Queue(args.root)
    with q.lock():
        if args.cmd=="enqueue": view(q.create(widgets(args.widgets),args.source_head))
        elif args.cmd=="adopt":
            d=load(args.dispatch_json)
            view(q.create(widgets(d["widgets"]),args.source_head,d["request_id"],d["workflow_run_id"]))
        elif args.cmd=="retry":
            j=q.get(args.request_id)
            require(j["status"] in ("failed","partial_failure") and j["attempt"]<3 and j.get("dispatch_recovery",{}).get("state")!="absent-confirmed","Only failed requests not handled by dispatch recovery can be retried (maximum 3 attempts)")
            require(not any(x.get("retry_of")==j["request_id"] for x in q.all()),"Retry already created")
            ws=[w for w in j["widgets"] if w not in j["staged"]]
            view(q.create(ws,args.source_head,parent=j["request_id"],attempt=j["attempt"]+1))
        elif args.cmd=="tick":
            token=args.root/"token"
            require(not token.is_symlink() and token.stat().st_uid==os.getuid() and not (token.stat().st_mode&0o077),"Token file must be private")
            q.github=GitHub(token.read_text().strip())
            j=q.tick()
            if j:view(j)
            else:print("VWE queue idle")
        else:
            jobs=q.all()
            if not jobs: print("VWE queue empty")
            for j in jobs:view(j)

if __name__=="__main__":
    try: main()
    except (Invalid,Network,OSError,KeyError,ValueError) as e:
        print("VWE:",str(e)[:1000]);raise SystemExit(1)
