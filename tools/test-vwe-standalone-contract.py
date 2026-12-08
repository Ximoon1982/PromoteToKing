#!/usr/bin/env python3
"""Verify the new VWE contract against actual worker artifacts, including tampering."""
import copy, importlib.util, io, json, sys, zipfile
from pathlib import Path
def load(name):
    s=importlib.util.spec_from_file_location(name,Path(__file__).with_name(name+".py"))
    m=importlib.util.module_from_spec(s);s.loader.exec_module(m);return m
q=load("vwe-queue");g=load("vwe-generate")
assert set(q.WIDGETS)==set(g.WIDGETS) and q.COLOR==g.COLOR
assert len(q.WIDGETS)==7
for w in q.STANDALONE:
    for size in [(520,100),(520,714),(520,1664),(520,2500)]:
        assert q.dimensions(w,*size) and g.dimensions(w,*size)
    for size in [(519,714),(520,99),(520,715),(520,2502)]:
        assert not q.dimensions(w,*size) and not g.dimensions(w,*size)
for w in set(q.WIDGETS)-q.STANDALONE:
    assert q.dimensions(w,*q.WIDGETS[w]) and not q.dimensions(w,520,2500)
def zipfiles(files):
    o=io.BytesIO()
    with zipfile.ZipFile(o,"w",zipfile.ZIP_DEFLATED) as z:
        for n,b in files.items():z.writestr(n,b)
    return o.getvalue()
def dump(obj):return json.dumps(obj).encode()
def reject(files,job,w):
    try:q.validate_widget(zipfiles(files),job,w)
    except q.Invalid:return
    raise AssertionError("Tampered artifact accepted: "+w)
root=Path(sys.argv[1]);report=json.loads((root/"report.json").read_text())
job={k:report[k] for k in ("request_id","source_head","run_id","run_attempt")}
job.update(widgets=report["requested_widgets"],conclusion="success",report=report)
assert q.parse_report(zipfiles({"report.json":dump(report)}),job)==report
for w in q.STANDALONE:
    files={p.name:p.read_bytes() for p in (root/w).iterdir()}
    assert q.validate_widget(zipfiles(files),job,w)==files
    assert g.validate_mp4(root/w/(w+".mp4"),w)==report["results"][w]["video"]
    bad=files.copy();bad[w+".mp4"]+=b"x";reject(bad,job,w)
    # Even internally self-consistent manifests with unqualified color/source
    # or height cannot pass the IONOS queue validation.
    for field,val in [("color_space","smpte170m"),("height",2502),("duration_seconds",0.04),("source","fixture")]:
        bad=files.copy();j=copy.deepcopy(job)
        man=json.loads(bad["manifest.json"]);meta=json.loads(bad[w+".json"])
        meta[field]=val
        if field!="source":
            man["video"][field]=val
            j["report"]["results"][w]["video"][field]=val
        bad[w+".json"]=dump(meta)
        for ent in man["files"]:
            if ent["name"]==w+".json":ent.update(bytes=len(bad[w+".json"]),sha256=q.sha(bad[w+".json"]))
        bad["manifest.json"]=dump(man)
        reject(bad,j,w)
    print("PASS exact identity, hashes, color, size, duration and negative cases:",w)
