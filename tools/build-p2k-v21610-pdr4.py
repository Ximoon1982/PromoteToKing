#!/usr/bin/env python3
"""Cumulative PDR overlay from the exact qualified 2.16.10 installer."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="71d14ac0300c025b5b33652ace39e00f992c1543"
BASE_SHA="0df10aa0d8448e7e5a2b96892945570a6e2e769bc442789de99b1c24ad9b26e2"
OVERLAY=("config/site-branding.js","assets/js/site-config.js","assets/js/pages/site-tabs.js","assets/js/pages/ui-version-gate.js","assets/js/pages/dashboard-v2.js","assets/js/dashboard/dashboard-bootstrap.js","assets/js/pages/dashboard-pdr.js","assets/css/dashboard-pdr.css","assets/css/dashboard-v2.css","assets/js/pages/dashboard-v3.js","assets/js/dashboard/match-assistant.js",)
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
    assert old["source_head"]==BASE and old["version"]=="2.16.10"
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
    key=f"p2k-2.16.10-{head[:12]}-{sha((head+'|pdr').encode())[:16]}"
    ui=files["payload/ui-v2.html"];assert old["cache_key"].encode() in ui
    ui=ui.replace(old["cache_key"].encode(),key.encode()).replace(b"Play together. Improve together. Promote to King.",b"More than a game, more than a club.")
    for page in (b"hall",b"insights"):
        needle=b'<button data-public-page="'+page+b'" type="button">'
        assert ui.count(needle)==1
        ui=ui.replace(needle,needle[:-1]+b" hidden disabled>")
    ui=ui.replace(b'id="findMoreMatchesLink" type="button">',b'id="findMoreMatchesLink" type="button" disabled>')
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
    files["payload/VERSION"]=b"2.16.10\n"
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={**old,"version":"2.16.10","source_head":head,"cache_key":key,"build_id":"p2k-pdr-"+head[:12],"qualification_workflow":"p2k-v21610-pdr4.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.10","source_head":BASE}]+old["accepted_public_builds"]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v21610-pdr-access.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.10_PDR_RC";archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"payload files",len(paths),flush=True)
if __name__=="__main__":main()
