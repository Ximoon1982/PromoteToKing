#!/usr/bin/env python3
"""Build a cumulative 2.16.6 correction overlay from the exact qualified CC installer."""
import hashlib,json,re,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="8630932ecdcb57dfad6cd533be97f37f0df06289"
PYR9="1f40852abed598ddac611c469e67bac024c441ed"
BASE_ZIP_SHA="01920c7b84ebcd051e691ee0242e2aed3e28c8dca59348b589fa3b1e1257c5c3"
OVERLAY=[
 "FindMatch.htm","AnalyzeMatches.htm",
 "assets/js/pages/find-match.js","assets/js/dashboard/match-assistant.js",
 "assets/js/shared/recruitment-lineup-core.js","assets/js/shared/upcoming-analysis-core.js",
 "assets/js/pages/analyze-match.js","assets/js/shared/match-lineup-model.js",
 "server/widgets/public/embed.php","server/team-points/public/personal-recap.php",
 "server/team-points/src/PersonalRecap/Store.php","assets/recap/index.html",
 "assets/css/personal-recap-story.css","assets/js/pages/personal-recap.js",
 "assets/admin/personal-recap.html","assets/js/admin/personal-recap.js",
 "tools/vwe-queue.py","tools/vwe-schedule.py","tools/vwe-pump.py","tools/vwe-sources.py",
 "tools/vwe-release-launcher.py","server/widgets/src/VideoQueueAdmin.php",
 "server/widgets/public/video-queue.php","assets/js/admin/vwe-admin.js",
 "assets/admin/video-widget-engine.html","assets/js/admin/admin-session-controller.js",
]
def sha(b):return hashlib.sha256(b).hexdigest()
def git(*a):return subprocess.check_output(["git",*a],cwd=ROOT,text=True).strip()
def bust(data,asset,key):
    pat=rb'('+re.escape(asset.encode())+rb')(?:\?v=[^"\'\s<>]*)?(?=["\'])'
    data,n=re.subn(pat,lambda m:m.group(1)+b'?v='+key.encode(),data)
    assert n>0,asset
    return data
def main():
    source=Path(sys.argv[1]);head=git("rev-parse","HEAD")
    subprocess.check_call(["git","merge-base","--is-ancestor",BASE,head],cwd=ROOT)
    assert sha(source.read_bytes())==BASE_ZIP_SHA,"Unexpected baseline installer"
    with zipfile.ZipFile(source) as z:
        assert z.testzip() is None
        name=next(n for n in z.namelist() if n.endswith("/CANDIDATE_RELEASE.json"))
        prefix=name[:-len("CANDIDATE_RELEASE.json")]
        assert all(n.startswith(prefix) for n in z.namelist())
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith("/")}
    old=json.loads(files["CANDIDATE_RELEASE.json"])
    assert old["source_head"]==BASE and old["version"]=="2.16.5"
    assert sha(files["CANDIDATE_PAYLOAD.sha256"])==old["payload_manifest_sha256"]
    paths=set();recovery=set()
    for manifest in ("CANDIDATE_PAYLOAD.sha256","RECOVERY_PLANE.sha256"):
        for line in files[manifest].decode().splitlines():
            if not line.strip():continue
            digest,path=line.split(None,1);path=path.strip().removeprefix("./")
            assert sha(files["payload/"+path])==digest,path
            (paths if manifest=="CANDIDATE_PAYLOAD.sha256" else recovery).add(path)
    assert not recovery.intersection(OVERLAY)
    for p in OVERLAY:
        files["payload/"+p]=(ROOT/p).read_bytes();paths.add(p)
    key=f"p2k-2.16.6-{head[:12]}-{sha((head+'|corrective').encode())[:16]}"
    ui=files["payload/ui-v2.html"]
    assert old["cache_key"].encode() in ui
    ui=ui.replace(old["cache_key"].encode(),key.encode())
    for asset in ("assets/js/dashboard/match-assistant.js","assets/js/admin/admin-session-controller.js"):
        ui=bust(ui,asset,key)
    files["payload/ui-v2.html"]=ui
    files["payload/AnalyzeMatch.html"]=bust(bust(files["payload/AnalyzeMatch.html"],"assets/js/pages/analyze-match.js",key),"assets/js/shared/match-lineup-model.js",key)
    files["payload/server/widgets/public/embed.php"]=bust(files["payload/server/widgets/public/embed.php"],"assets/js/shared/recruitment-lineup-core.js",key)
    files["payload/VERSION"]=b"2.16.6\n"
    assert json.loads(files["payload/tools/vwe-release.json"])["renderer_head"]==BASE
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={"schema_version":1,"version":"2.16.6","source_head":head,"cache_key":key,"build_id":"p2k-v2166-"+head[:12],"qualification_workflow":"p2k-v2166-release.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.5","source_head":x} for x in (BASE,PYR9)]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v2166-release.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.6_CORRECTIVE_RC"
    archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"overlay files",len(paths),flush=True)
if __name__=="__main__":main()
