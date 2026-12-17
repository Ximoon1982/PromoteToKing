#!/usr/bin/env python3
"""Cumulative GAO2 optimization from qualified GAO1."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="f78f123f1c37cfce90e0b25cf8f99e7d60f3dc98"
BASE_SHA="09d137bbffa26009ab0aa88948aff32f36c033c888b28626464e12a24483bde5"
OVERLAY=["server/team-points-green/src/AcquisitionReuse.php","server/team-points/public/analyzer-green-details.php","assets/js/pages/match-creation-analyzer.js","server/team-points/src/Repository.php","server/team-points/src/ClubIntelligenceService.php","assets/js/pages/club-intelligence.js","server/team-points-green/src/StartedActivity.php","assets/js/pages/recruit-match-v2-core.js","assets/js/pages/recruit-match.js","assets/js/pages/recruit-match-v2121-bootstrap.js","ClubIntelligence.html","assets/js/pages/dashboard-insights.js","assets/js/dashboard/insights-controller.js"]
RECOVERY_OVERLAY=()
def sha(b):return hashlib.sha256(b).hexdigest()
def main():
    source=Path(sys.argv[1])
    head=subprocess.check_output(["git","rev-parse","HEAD"],cwd=ROOT,text=True).strip()
    subprocess.check_call(["git","merge-base","--is-ancestor",BASE,head],cwd=ROOT)
    assert sha(source.read_bytes())==BASE_SHA,"Unexpected baseline ZIP"
    with zipfile.ZipFile(source) as z:
        assert z.testzip() is None
        name=next(n for n in z.namelist() if n.endswith("/CANDIDATE_RELEASE.json"))
        prefix=name[:-len("CANDIDATE_RELEASE.json")]
        assert all(n.startswith(prefix) for n in z.namelist())
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith("/")}
    old=json.loads(files["CANDIDATE_RELEASE.json"])
    assert old["source_head"]==BASE and old["version"]=="2.16.12"
    assert sha(files["CANDIDATE_PAYLOAD.sha256"])==old["payload_manifest_sha256"]
    paths=set();recovery=set()
    for manifest in ("CANDIDATE_PAYLOAD.sha256","RECOVERY_PLANE.sha256"):
        for line in files[manifest].decode().splitlines():
            if not line.strip():continue
            digest,path=line.split(None,1);path=path.strip().removeprefix("./")
            assert sha(files["payload/"+path])==digest,path
            (paths if manifest=="CANDIDATE_PAYLOAD.sha256" else recovery).add(path)
    assert not set(OVERLAY)&recovery
    for p in OVERLAY:files["payload/"+p]=(ROOT/p).read_bytes();paths.add(p)
    assert not set(RECOVERY_OVERLAY)&paths
    for p in RECOVERY_OVERLAY:files["payload/"+p]=(ROOT/p).read_bytes();recovery.add(p)
    assert len(recovery)==7
    files["RECOVERY_PLANE.sha256"]="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(recovery)).encode()
    key=f"p2k-2.16.12-{head[:12]}-{sha((head+'|gao2').encode())[:16]}"
    ui=files["payload/ui-v2.html"];assert old["cache_key"].encode() in ui
    ui=ui.replace(old["cache_key"].encode(),key.encode())
    import re
    for asset in (b"assets/js/pages/ui-version-gate.js",b"assets/js/pages/dashboard-v2.js",b"assets/js/admin/admin-shell.js",b"assets/js/admin/admin-session-controller.js",b"assets/js/admin/tool-registry.js",b"assets/js/dashboard/insights-controller.js",b"assets/js/dashboard/match-assistant.js",b"assets/css/dashboard-v2.css",b"config/site-branding.js",b"assets/js/site-config.js",b"assets/js/dashboard/dashboard-bootstrap.js"):
        ui,n=re.subn(re.escape(asset)+rb'(?:\?v=[^"\'\s<>]*)?',lambda m:asset+b'?v='+key.encode(),ui)
        assert n==1,"Unexpected shell asset reference: "+asset.decode()
    index=files["payload/index.html"]
    index,n=re.subn(rb'assets/js/pages/ui-version-gate\.js(?:\?v=[^"\'\s<>]*)?',lambda m:b'assets/js/pages/ui-version-gate.js?v='+key.encode(),index)
    assert n==1,"Unexpected classic gate reference"
    index=index.replace(b"Play together. Improve together. Promote to King.",b"More than a game, more than a club.")
    for asset in (b"config/site-branding.js",b"assets/js/site-config.js",b"assets/js/pages/site-tabs.js"):
        index,n=re.subn(re.escape(asset)+rb'(?:\?v=[^\x22\x27\s<>]*)?',lambda m:asset+b'?v='+key.encode(),index)
        assert n==1,asset
    files["payload/index.html"]=index
    assert ui.count(b\'data-key="last_activity">Last activity\')==1
    ui=ui.replace(b\'data-key="last_activity">Last activity\',b\'data-key="last_activity">Last started P2K match\')
    files["payload/ui-v2.html"]=ui
    find=files["payload/FindMatch.htm"]
    find,n=re.subn(rb"assets/js/pages/find-match\.js(?:\?v=[^\x22\x27\s<>]*)?",lambda m:b"assets/js/pages/find-match.js?v="+key.encode(),find)
    assert n==1,"Unexpected FindMatch script reference"
    files["payload/FindMatch.htm"]=find
    for p in paths:
        if p.lower().endswith((".html",".htm")):
            data=files["payload/"+p]
            data=re.sub(rb'(assets/js/shared/(?:api-(?:client|request-coordinator)|real-oauth)\.js)(?:\?v=[^\x22\x27\s<>]*)?',lambda m:m.group(1)+b'?v='+key.encode(),data)
            files["payload/"+p]=data
    for html,asset in (("RecruitMatch.html","assets/js/pages/recruit-match-v2121-bootstrap.js"),("MatchCreationAnalyzer.htm","assets/js/pages/match-creation-analyzer.js")):
        path="payload/"+html
        data,n=re.subn(re.escape(asset.encode())+rb'(?:\?v=[^\x22\x27\s<>]*)?',lambda m:asset.encode()+b'?v='+key.encode(),files[path])
        assert n==1,asset
        files[path]=data
    for p,token in (("ClubIntelligence.html",b"p2k-2.16.12-gao2-club"),("assets/js/dashboard/insights-controller.js",b"p2k-2.16.12-gao2-insights")):
        data=files["payload/"+p]
        assert data.count(token)==1
        files["payload/"+p]=data.replace(token,key.encode())
    bootstrap="payload/assets/js/pages/recruit-match-v2121-bootstrap.js"
    assert files[bootstrap].count(b"p2k-2.16.12-gao2")==2
    files[bootstrap]=files[bootstrap].replace(b"p2k-2.16.12-gao2",key.encode())
    assert {"index.html","ui-v2.html","FindMatch.htm","VERSION"}<=paths
    files["payload/VERSION"]=b"2.16.12\n"
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={**old,"version":"2.16.12","source_head":head,"cache_key":key,"build_id":"p2k-pra-g3-6-gao2-"+head[:12],"qualification_workflow":"p2k-v21612-pra-g1.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.12","source_head":BASE}]+old["accepted_public_builds"]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v21612-gao2.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.12_GAO2_RC";archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"payload files",len(paths),"recovery files",len(recovery),flush=True)
if __name__=="__main__":main()
