#!/usr/bin/env python3
"""Cumulative release-control installation-progress candidate from verified GAO2."""
import hashlib
import json
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = "41bda84d741b65e77a31074be102d7dd02fb015a"
BASE_SHA = "1bd0fe3c36766cba78ecf48d3db377e7ed1d465a0aa7b52fe1be807f3a211001"
RECOVERY = ("ReleaseControl.php", "server/release-control/src/ReleasePackageUploadInstaller.php",
            "server/release-control/public/release-control-upload.js")

def sha(data):
    return hashlib.sha256(data).hexdigest()

def main():
    source = Path(sys.argv[1])
    head = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    subprocess.check_call(["git", "merge-base", "--is-ancestor", BASE, head], cwd=ROOT)
    assert sha(source.read_bytes()) == BASE_SHA
    with zipfile.ZipFile(source) as z:
        assert z.testzip() is None
        name, = [n for n in z.namelist() if n.endswith("/CANDIDATE_RELEASE.json")]
        prefix = name[:-len("CANDIDATE_RELEASE.json")]
        assert all(n.startswith(prefix) for n in z.namelist())
        files = {n[len(prefix):]: z.read(n) for n in z.namelist() if not n.endswith("/")}
    old = json.loads(files["CANDIDATE_RELEASE.json"])
    assert old["source_head"] == BASE and old["version"] == "2.16.12"
    assert sha(files["CANDIDATE_PAYLOAD.sha256"]) == old["payload_manifest_sha256"]
    manifests = {}
    for manifest in ("CANDIDATE_PAYLOAD.sha256", "RECOVERY_PLANE.sha256"):
        paths = set()
        for line in files[manifest].decode().splitlines():
            if not line.strip():
                continue
            digest, path = line.split(None, 1)
            path = path.strip().removeprefix("./")
            assert sha(files["payload/" + path]) == digest, path
            assert path not in paths
            paths.add(path)
        manifests[manifest] = paths
    payload, recovery = manifests.values()
    assert len(recovery) == 7 and not set(RECOVERY) & payload
    for p in RECOVERY:
        files["payload/" + p] = (ROOT / p).read_bytes()
        recovery.add(p)
    assert len(recovery) == 8
    key = f"p2k-2.16.12-{head[:12]}-{sha((head+'|rcp1').encode())[:16]}"
    old_key = old["cache_key"].encode()
    # No app functionality change: update only the previous release cache identity.
    for p in payload:
        files["payload/" + p] = files["payload/" + p].replace(old_key, key.encode()) if p.lower().endswith((".html", ".htm", ".js")) else files["payload/" + p]
    assert key.encode() in files["payload/ui-v2.html"]
    for manifest, paths in manifests.items():
        files[manifest] = "".join(sha(files["payload/" + p]) + "  ./" + p + "\n" for p in sorted(paths)).encode()
    meta = {**old, "source_head":head, "cache_key":key, "build_id":"p2k-pra-g3-6-gao2-rcp1-"+head[:12],
            "qualification_workflow":"p2k-v21612-rcp1.yml", "payload_manifest_sha256":sha(files["CANDIDATE_PAYLOAD.sha256"]),
            "accepted_public_builds":[{"version":"2.16.12","source_head":BASE}]+old["accepted_public_builds"]}
    files["CANDIDATE_RELEASE.json"] = (json.dumps(meta, indent=2)+"\n").encode()
    files["README.txt"] += b"\n" + (ROOT / "docs/v21612-rcp1.md").read_bytes()
    out = ROOT / "dist"
    out.mkdir(exist_ok=True)
    label = "P2K_2.16.12_RCP1_RC"
    archive = out / (label + "_" + head[:12] + ".zip")
    with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for path, data in sorted(files.items()):
            z.writestr(label+"/"+path, data)
    with zipfile.ZipFile(archive) as z:
        assert z.testzip() is None
    (out/"SHA256SUMS").write_text(sha(archive.read_bytes())+"  "+archive.name+"\n")
    print("PACKAGE", archive.name, "SHA256", sha(archive.read_bytes()), "payload", len(payload), "recovery", len(recovery), flush=True)

if __name__ == "__main__":
    main()
