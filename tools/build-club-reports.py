#!/usr/bin/env python3
"""Build a guarded 2.16.4 Release Control overlay; never deploy."""
import hashlib,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
def git(*args):return subprocess.check_output(["git",*args],cwd=ROOT,text=True).strip()
def sha(b):return hashlib.sha256(b).hexdigest()
def get(path):return subprocess.check_output(["curl","--fail","--silent","--show-error","--max-time","40","-A","Mozilla/5.0","https://www.promotetoking.org/"+path])
head=git("rev-parse","HEAD")
base="d342316f60fab4c65b81b8f285e7f820d9b49540"
assert subprocess.run(["git","merge-base","--is-ancestor",base,head],cwd=ROOT).returncode==0
live=get("ui-v2.html")
m=re.search(rb'p2k-(2\.16\.[34])-([0-9a-f]{12})-([0-9a-f]{16})',live)
if not m:raise SystemExit("Expected installed stamped 2.16.3 or 2.16.4 build; refusing unsafe overlay.")
liveversion=m.group(1).decode()
livehead=git("rev-parse",m.group(2).decode()+"^{commit}")
qualified_priors={"8fa4d317fde12d15ca46e7925aa865f7a134de78","1246a5c97fc3bdee5cc12e1424c477083ca5e0fd","9c8b90e00eb28993de355bca7be06ac7bc165866","b1adbe33f211ca36954dab8c24e4469aff8bd567"}
if liveversion=="2.16.4" and livehead not in qualified_priors:
    raise SystemExit("Unexpected installed 2.16.4 build; refusing to overwrite newer work.")
prior=livehead
expected=prior if liveversion=="2.16.4" else base
for p in ["assets/js/admin/admin-shell.js","assets/js/admin/tool-registry.js"]:
    baseline=subprocess.check_output(["git","show",expected+":"+p],cwd=ROOT)
    if get(p+"?v="+livehead)!=baseline:raise SystemExit("Installed source differs from audited baseline: "+p)
if liveversion=="2.16.4":
    for p in ["assets/js/admin/club-reports.js","assets/css/club-reports.css","assets/admin/club-reports.html"]:
        if get(p+"?v="+livehead)!=subprocess.check_output(["git","show",prior+":"+p],cwd=ROOT):raise SystemExit("Installed CRG source differs: "+p)
key=f"p2k-2.16.4-{head[:12]}-{sha((head+'|club-reports').encode())[:16]}"
# Preserve actual deployed UI, changing only cache stamps for this release.
live=live.replace(m.group(0),key.encode())
for p in [b"admin-shell",b"tool-registry"]:
    live,n=re.subn(rb"assets/js/admin/"+p+rb"\.js(?:\?v=[^\"'\s<>]*)?",b"assets/js/admin/"+p+b".js?v="+key.encode(),live)
    assert n==1
paths=["VERSION","ui-v2.html","assets/js/admin/admin-shell.js","assets/js/admin/tool-registry.js","assets/admin/club-reports.html","assets/css/club-reports.css","assets/js/admin/club-reports.js","server/team-points/public/club-reports.php"]
paths+=["server/team-points/src/ClubReports/"+p for p in ["ReportPeriod.php","ReportStore.php","ReportDataService.php","RecognitionPolicy.php","PublicationContent.php"]]
out=ROOT/"dist";directory=out/"P2K_2.16.4_ClubReports_RC";payload=directory/"payload";payload.mkdir(parents=True,exist_ok=True)
def write(path,data):
    target=payload/path;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(data)
for p in paths:write(p,b"2.16.4\n" if p=="VERSION" else live if p=="ui-v2.html" else (ROOT/p).read_bytes())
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
meta={"schema_version":1,"version":"2.16.4","source_head":head,"cache_key":key,"build_id":"p2k-crg-"+head[:12],"qualification_workflow":"p2k-club-reports.yml","payload_manifest_sha256":sha(manifest.encode()),"accepted_public_builds":[{"version":liveversion,"source_head":livehead}]}
(directory/"CANDIDATE_RELEASE.json").write_text(json.dumps(meta,indent=2)+"\n")
(directory/"README.txt").write_text((ROOT/"docs/club-reports.md").read_text())
archive=out/(directory.name+"_"+head[:12]+".zip")
with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for f in sorted(directory.rglob("*")):
        if f.is_file():z.write(f,f.relative_to(directory))
with zipfile.ZipFile(archive) as z:assert z.testzip() is None
(out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
print(archive)
