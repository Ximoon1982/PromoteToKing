#!/usr/bin/env python3
"""Cumulative PRA-B2 competitive relevance and diagnostic correction from the exact qualified 2.16.11 installer."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="831e9fec4ad4866c9dbc80514e2e048cb1d84823"
BASE_SHA="1425fd7f247ec3eaed980606e93e0bf9ba7de88cde7de040646f6a365490971e"
OVERLAY=("api/emailalerts/index.php","server/emailalerts/src/Simulation.php","server/widgets/src/RecruitmentNeed.php","server/widgets/src/RecruitmentRadarGreenReadService.php","server/team-points-green/src/GreenRepository.php","assets/js/widgets/p2k-recruitment-radar-v2159.js","server/widgets/public/embed.php","assets/css/emailalerts.css",)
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
    assert old["source_head"]==BASE and old["version"]=="2.16.11"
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
    key=f"p2k-2.16.11-{head[:12]}-{sha((head+'|pra-b2').encode())[:16]}"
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
    files["payload/ui-v2.html"]=ui
    find=files["payload/FindMatch.htm"]
    find,n=re.subn(rb"assets/js/pages/find-match\.js(?:\?v=[^\x22\x27\s<>]*)?",lambda m:b"assets/js/pages/find-match.js?v="+key.encode(),find)
    assert n==1,"Unexpected FindMatch script reference"
    files["payload/FindMatch.htm"]=find
    assert {"index.html","ui-v2.html","FindMatch.htm","VERSION"}<=paths
    files["payload/VERSION"]=b"2.16.11\n"
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={**old,"version":"2.16.11","source_head":head,"cache_key":key,"build_id":"p2k-pra-b2-"+head[:12],"qualification_workflow":"p2k-v21611-pra-a.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.11","source_head":BASE}]+old["accepted_public_builds"]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v21611-pra-b2.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.11_PRA_B2_RC";archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"payload files",len(paths),flush=True)
if __name__=="__main__":main()
