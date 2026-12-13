#!/usr/bin/env python3
"""Cumulative, guarded overlay from the exact qualified PYR9 installer."""
import hashlib,json,subprocess,sys,zipfile
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
BASE="1f40852abed598ddac611c469e67bac024c441ed"
BASE_ZIP_SHA="68de6991508d7d539088deac9a0d1581e87f4f4b4caae688b1273e7041e333c8"
def sha(b):return hashlib.sha256(b).hexdigest()
def git(*a):return subprocess.check_output(["git",*a],cwd=ROOT,text=True).strip()
def main():
    source=Path(sys.argv[1])
    head=git("rev-parse","HEAD")
    assert git("rev-parse","HEAD^")==BASE,"Unexpected parent"
    assert sha(source.read_bytes())==BASE_ZIP_SHA,"Unexpected baseline installer"
    with zipfile.ZipFile(source) as z:
        assert z.testzip() is None
        name=next(n for n in z.namelist() if n.endswith("/CANDIDATE_RELEASE.json"))
        prefix=name[:-len("CANDIDATE_RELEASE.json")]
        files={n[len(prefix):]:z.read(n) for n in z.namelist() if not n.endswith("/")}
    old=json.loads(files["CANDIDATE_RELEASE.json"])
    assert old["source_head"]==BASE and old["version"]=="2.16.5"
    assert sha(files["CANDIDATE_PAYLOAD.sha256"])==old["payload_manifest_sha256"]
    paths=[]
    for manifest in ("CANDIDATE_PAYLOAD.sha256","RECOVERY_PLANE.sha256"):
        for line in files[manifest].decode().splitlines():
            if not line.strip():continue
            digest,path=line.split(None,1);path=path.strip().removeprefix("./")
            assert sha(files["payload/"+path])==digest,path
            if manifest=="CANDIDATE_PAYLOAD.sha256":paths.append(path)
    # The currently promoted release's existing six sealed VWE worker files
    # are inherited. Change only the renderer marker and the public UI stamp.
    # Standalone-club queue/source development must not be included.
    marker="tools/vwe-release.json"
    assert marker not in paths
    files["payload/"+marker]=(json.dumps({"schema":1,"renderer_head":head,"dispatch_ref":"vwe-render/"+head},indent=2)+"\n").encode()
    paths.append(marker)
    key=f"p2k-2.16.5-{head[:12]}-{sha((head+'|vwe-cc').encode())[:16]}"
    ui=files["payload/ui-v2.html"]
    assert old["cache_key"].encode() in ui
    files["payload/ui-v2.html"]=ui.replace(old["cache_key"].encode(),key.encode())
    manifest="".join(sha(files["payload/"+p])+"  ./"+p+"\n" for p in sorted(paths)).encode()
    files["CANDIDATE_PAYLOAD.sha256"]=manifest
    meta={"schema_version":1,"version":"2.16.5","source_head":head,"cache_key":key,"build_id":"p2k-vwe-cc-"+head[:12],"qualification_workflow":"p2k-v2165-vwe-cc.yml","payload_manifest_sha256":sha(manifest),"accepted_public_builds":[{"version":"2.16.5","source_head":BASE}]}
    files["CANDIDATE_RELEASE.json"]=(json.dumps(meta,indent=2)+"\n").encode()
    files["README.txt"]+=b"\n"+(ROOT/"docs/v2165-vwe-cc.md").read_bytes()
    out=ROOT/"dist";out.mkdir(exist_ok=True)
    label="P2K_2.16.5_PYR9_VWE_CC_RC"
    archive=out/(label+"_"+head[:12]+".zip")
    with zipfile.ZipFile(archive,"w",zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for path,data in sorted(files.items()):z.writestr(label+"/"+path,data)
    with zipfile.ZipFile(archive) as z:assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE",archive.name,"SHA256",sha(archive.read_bytes()),"overlay files",len(paths),flush=True)
if __name__=="__main__":main()
