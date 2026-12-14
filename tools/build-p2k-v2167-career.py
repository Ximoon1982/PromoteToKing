#!/usr/bin/env python3
"""Cumulative MAD_MPG_RPM overlay from the exact qualified 2.16.6 installer."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="e45de1a1fb51db9745a856bc87f0859866e92316"
BASE_SHA="7dd3123f45ddcd373e5f817b71656728ac10254e1db64c7283df99246aa6016a"
OVERLAY=("server/team-points/src/CareerProgression.php","server/team-points/src/AnalyticsBuilder.php","server/team-points/src/Repository.php","server/team-points/public/player-profile.php","assets/js/dashboard/insights-controller.js","assets/js/pages/dashboard-insights.js","assets/js/pages/dashboard-insights-charts.js")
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
    assert old["source_head"]==BASE and old["version"]=="2.16.6"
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
    key=f"p2k-2.16.7-{head[:12]}-{sha((head+'|career').encode())[:16]}"
    ui=files["payload/ui-v2.html"];assert old["cache_key"].encode() in ui
    ui=ui.replace(old["cache_key"].encode(),key.encode())
    import re
    ui,n=re.subn(rb'(assets/js/dashboard/insights-controller\.js)(?:\?v=[^"\'\s<>]*)?',lambda m:m.group(1)+b'?v='+key.encode(),ui)
    assert n==1,"Unexpected controller script reference"
    files["payload/ui-v2.html"]=ui
    files["payload/VERSION"]=b"2.16.7\n"
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={**old,"version":"2.16.7","source_head":head,"cache_key":key,"build_id":"p2k-career-"+head[:12],"qualification_workflow":"p2k-v2167-career.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.6","source_head":BASE}]+old["accepted_public_builds"]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v2167-career.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.7_MAD_MPG_RPM_RC";archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"payload files",len(paths),flush=True)
if __name__=="__main__":main()
