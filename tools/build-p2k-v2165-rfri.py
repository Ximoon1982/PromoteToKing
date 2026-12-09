#!/usr/bin/env python3
"""Build a guarded RFRI-only 2.16.5 Release Control overlay; never deploy."""
import hashlib,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
def git(*args):return subprocess.check_output(["git",*args],cwd=ROOT,text=True).strip()
def sha(b):return hashlib.sha256(b).hexdigest()
def get(path):return subprocess.check_output(["curl","--fail","--silent","--show-error","--max-time","40","-A","Mozilla/5.0","https://www.promotetoking.org/"+path])
head=git("rev-parse","HEAD")
base="9c82d5bf2dad0142e67805adb312bc551d302bf0"
assert subprocess.run(["git","merge-base","--is-ancestor",base,head],cwd=ROOT).returncode==0
live=get("ui-v2.html")
m=re.search(rb'p2k-(2\.16\.4)-([0-9a-f]{12})-([0-9a-f]{16})',live)
if not m:raise SystemExit("Expected installed stamped 2.16.4 build; refusing unsafe overlay.")
liveversion=m.group(1).decode()
livehead=git("rev-parse",m.group(2).decode()+"^{commit}")
if livehead!=base:raise SystemExit("Expected installed 2.16.4 revision 5; refusing incomplete overlay.")
# Preserve production HTML and all unrelated source versions. Validate modified
# JS/CSS against the exact audited main baseline before overlaying the new files.
existing=["assets/js/pages/analyze-match.js","assets/js/pages/match-creation-analyzer.js","assets/js/pages/match-creation-charts.js","assets/css/match-creation-analyzer.css"]
for p in existing:
    baseline=subprocess.check_output(["git","show",base+":"+p],cwd=ROOT)
    if get(p+"?v="+livehead)!=baseline:raise SystemExit("Installed source differs from audited baseline: "+p)
key=f"p2k-2.16.5-{head[:12]}-{sha((head+'|rfri').encode())[:16]}"
live=live.replace(m.group(0),key.encode())
# Patch only the exact existing script/style references in the live HTML.
patched={}
for p,page in [("AnalyzeMatch.html","analyze-match"),("MatchCreationAnalyzer.htm","match-creation-analyzer")]:
    html=get(p+"?v="+livehead)
    pattern=rb'<script src="assets/js/pages/'+page.encode()+rb'\.js(?:\?v=[^"]*)?"></script>'
    insertion=b'<script src="assets/js/shared/match-lineup-model.js?v='+key.encode()+b'"></script>'
    if page!="analyze-match":insertion+=b'<script src="assets/js/shared/registration-forecast.js?v='+key.encode()+b'"></script>'
    insertion+=b'<script src="assets/js/pages/'+page.encode()+b'.js?v='+key.encode()+b'"></script>'
    html,n=re.subn(pattern,lambda _:insertion,html);assert n==1,p
    if page!="analyze-match":
        for path in [b"assets/js/pages/match-creation-charts.js",b"assets/css/match-creation-analyzer.css"]:
            html,n=re.subn(re.escape(path)+rb'(?:\?v=[^"]*)?',lambda _:path+b'?v='+key.encode(),html);assert n==1,path
    patched[p]=html
paths=["VERSION","ui-v2.html",*patched,*existing,"assets/js/shared/match-lineup-model.js","assets/js/shared/registration-forecast.js"]
out=ROOT/"dist";directory=out/"P2K_2.16.5_RFRI_RC";payload=directory/"payload";payload.mkdir(parents=True,exist_ok=True)
def write(path,data):
    target=payload/path;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(data)
for p in paths:write(p,b"2.16.5\n" if p=="VERSION" else live if p=="ui-v2.html" else patched[p] if p in patched else (ROOT/p).read_bytes())
previous=ROOT/"release-packages/v2.16.0/P2K_2.16.0_GAB_Verified_Alias_Games_RC.zip"
with zipfile.ZipFile(previous) as z:
    assert z.testzip() is None
    name=next(n for n in z.namelist() if n.endswith("RECOVERY_PLANE.sha256"));prefix=name[:-len("RECOVERY_PLANE.sha256")];manifest=z.read(name)
    for line in manifest.decode().splitlines():
        if not line.strip():continue
        digest,path=line.split(None,1);path=path.strip().removeprefix("./");data=z.read(prefix+"payload/"+path)
        assert sha(data)==digest and (ROOT/path).read_bytes()==data,"Recovery plane differs: "+path
        write(path,data)
    (directory/"RECOVERY_PLANE.sha256").write_bytes(manifest)
manifest="".join(sha((payload/p).read_bytes())+"  ./"+p+"\n" for p in sorted(paths))
(directory/"CANDIDATE_PAYLOAD.sha256").write_text(manifest)
meta={"schema_version":1,"version":"2.16.5","source_head":head,"cache_key":key,"build_id":"p2k-rfri-"+head[:12],"qualification_workflow":"p2k-v2165-rfri.yml","payload_manifest_sha256":sha(manifest.encode()),"accepted_public_builds":[{"version":liveversion,"source_head":livehead}]}
(directory/"CANDIDATE_RELEASE.json").write_text(json.dumps(meta,indent=2)+"\n")
(directory/"README.txt").write_text((ROOT/"docs/v2165-rfri.md").read_text())
archive=out/(directory.name+"_"+head[:12]+".zip")
with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for f in sorted(directory.rglob("*")):
        if f.is_file():z.write(f,f.relative_to(directory))
with zipfile.ZipFile(archive) as z:assert z.testzip() is None
(out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
print(archive)
