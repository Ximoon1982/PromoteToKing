#!/usr/bin/env python3
"""Build the scheduling UI overlay against the actual public UI stamp (paired worker revision)."""
import hashlib,json,re,subprocess,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
def git(*args):
    return subprocess.check_output(["git",*args],cwd=ROOT,text=True).strip()
def digest(data):return hashlib.sha256(data).hexdigest()
HEAD=git("rev-parse","HEAD")
RENDERER="9c2bb1b073e96c5101f56fdb04590dca1c1ab24c"
assert subprocess.run(["git","diff","--quiet",RENDERER,HEAD,"--",".github/workflows/p2k-vwe.yml","tools/vwe-generate.py","tools/vwe-prepare-renderer.sh","tools/generate-*-video.py"],cwd=ROOT).returncode==0,"Renderer changed after qualification"
BASELINE="cc2ea730e573828a1fdc9de948676900ce382816"
ui=subprocess.check_output(["curl","--fail","--silent","--show-error","--max-time","40","-A","Mozilla/5.0","https://www.promotetoking.org/ui-v2.html"])
m=re.search(rb'p2k-(2\.16\.3)-([0-9a-f]{12})-([0-9a-f]{16})',ui)
if not m:raise SystemExit("Public UI is not a stamped 2.16.3 build; refusing to build an unsafe overlay.")
base=git("rev-parse",m.group(2).decode()+"^{commit}")
assert base==BASELINE,"Expected installed VWE administration route-fix build cc2ea730e573"
for path in ["assets/js/admin/widgets-v2153.js","assets/js/admin/tool-registry.js"]:
    assert subprocess.run(["git","diff","--quiet",base,BASELINE,"--",path],cwd=ROOT).returncode==0,"Public admin source differs from POC baseline: "+path
key=f"p2k-2.16.3-{HEAD[:12]}-{digest((HEAD+'|vwe-unified').encode())[:16]}"
ui=ui.replace(m.group(0),key.encode())
pattern=rb'assets/js/admin/tool-registry\.js(?:\?v=[^"\'\s<>]*)?'
ui,n=re.subn(pattern,b'assets/js/admin/tool-registry.js?v='+key.encode(),ui)
assert n==1,"Expected exactly one tool-registry script"
# Preserve the live shell; fail closed if it differs from the pre-patch source.
live_shell=subprocess.check_output(["curl","--fail","--silent","--show-error","--max-time","40","-A","Mozilla/5.0","https://www.promotetoking.org/assets/js/admin/admin-shell.js?v="+base])
assert live_shell==subprocess.check_output(["git","show",base+":assets/js/admin/admin-shell.js"],cwd=ROOT),"Live admin shell differs from the expected source"
ui,n=re.subn(rb'assets/js/admin/admin-shell\.js(?:\?v=[^"\'\s<>]*)?',b'assets/js/admin/admin-shell.js?v='+key.encode(),ui)
assert n==1,"Expected exactly one admin-shell script"
paths=["VERSION","ui-v2.html","assets/js/admin/admin-shell.js","assets/admin/video-widget-engine.html","assets/js/admin/vwe-admin.js","assets/css/vwe-admin.css","server/widgets/src/VideoQueueAdmin.php","server/widgets/public/video-queue.php"]
paths+=["tools/"+p for p in ("vwe-queue.py","vwe-pump.py","vwe-schedule.py","vwe-sources.py","vwe-release-launcher.py","vwe-release.json")]
out=ROOT/"dist";out.mkdir(exist_ok=True)
directory=out/"P2K_2.16.3_VWE_Unified_RC"
payload=directory/"payload";payload.mkdir(parents=True,exist_ok=True)
def write(path,data):
    target=payload/path;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(data)
for p in paths:
    data=(json.dumps({"schema":1,"renderer_head":RENDERER,"dispatch_ref":"vwe-render/"+RENDERER},indent=2)+"\n").encode() if p=="tools/vwe-release.json" else b"2.16.3\n" if p=="VERSION" else ui if p=="ui-v2.html" else (ROOT/p).read_bytes()
    write(p,data)
# Retain the recovery plane exactly as in the repository's verified previous
# release package. If it has diverged, stop rather than silently modifying it.
previous=ROOT/"release-packages/v2.16.0/P2K_2.16.0_GAB_Verified_Alias_Games_RC.zip"
with zipfile.ZipFile(previous) as z:
    assert z.testzip() is None
    name=next(n for n in z.namelist() if n.endswith("RECOVERY_PLANE.sha256"))
    prefix=name[:-len("RECOVERY_PLANE.sha256")]
    manifest=z.read(name)
    for line in manifest.decode().splitlines():
        if not line.strip():continue
        sha,path=line.split(None,1);path=path.strip().removeprefix("./")
        data=z.read(prefix+"payload/"+path)
        assert digest(data)==sha and (ROOT/path).read_bytes()==data,"Recovery plane differs: "+path
        write(path,data)
    (directory/"RECOVERY_PLANE.sha256").write_bytes(manifest)
manifest="".join(digest((payload/p).read_bytes())+"  ./"+p+"\n" for p in sorted(paths))
(directory/"CANDIDATE_PAYLOAD.sha256").write_text(manifest)
meta={"schema_version":1,"version":"2.16.3","source_head":HEAD,"cache_key":key,"build_id":"p2k-vwe-unified-"+HEAD[:12],"qualification_workflow":"p2k-vwe-unified.yml","payload_manifest_sha256":digest(manifest.encode()),"accepted_public_builds":[{"version":"2.16.3","source_head":base}]}
(directory/"CANDIDATE_RELEASE.json").write_text(json.dumps(meta,indent=2)+"\n")
(directory/"README.txt").write_text((ROOT/"docs/vwe-schedule.md").read_text())
archive=out/(directory.name+"_"+HEAD[:12]+".zip")
with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
    for f in sorted(directory.rglob("*")):
        if f.is_file():z.write(f,f.relative_to(directory))
with zipfile.ZipFile(archive) as z:assert z.testzip() is None
(out/"SHA256SUMS").write_text(digest(archive.read_bytes())+"  "+archive.name+"\n")
print("PACKAGE",archive.name,"BASE",base,"SHA256",digest(archive.read_bytes()))
