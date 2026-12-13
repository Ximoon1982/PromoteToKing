#!/usr/bin/env python3
"""Exercise the actual renderer snapshot route, projection identity, and fixture exclusion."""
import copy,importlib.util,json,subprocess,sys,tempfile,time
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location("renderer",ROOT/"tools/generate-standalone-club-videos.py")
r=importlib.util.module_from_spec(spec);spec.loader.exec_module(r)
now=time.time()
class Response:
    ok=True
    status=200
    def __init__(self,data):self.data=data
    def json(self):return copy.deepcopy(self.data)
class Context:
    def __init__(self,slug,folder,data):
        self.slug=slug;self.folder=folder;self.data=data;self.request=self;self.calls=0
    def get(self,url,**kwargs):
        assert url==r.BASE+"/"+self.folder+"/Widget/api.php?action=video-source",url
        assert kwargs["max_redirects"]==0
        self.calls+=1;return Response(self.data)
for w,(folder,slug,fr) in r.CLUBS.items():
    data=r.fixture_events(slug)
    c=Context(slug,folder,data)
    result,fp=r.event_snapshot(c,w,False,now)
    assert c.calls==1 and result["teamSlug"]==slug
    assert fp==r.sources.digest(r.sources.standalone_event_projection(data,slug,now)[0])
    for key in ("videoSourceVersion","selectionRevision","teamSlug"):
        bad=copy.deepcopy(data);bad.pop(key)
        try:r.event_snapshot(Context(slug,folder,bad),w,False,now)
        except (ValueError,r.sources.SourceError):pass
        else:raise AssertionError("Invalid snapshot accepted: "+key)
    # A legacy cards response cannot silently replace a failed snapshot.
    print("PASS snapshot-only renderer acquisition",w)
with tempfile.TemporaryDirectory() as d:
    for w in r.IDS:
        out=Path(d)/(w+".mp4")
        subprocess.run([sys.executable,str(ROOT/"tools/generate-standalone-club-videos.py"),w,"--fixture","--output",str(out)],check=True)
        meta=json.loads(out.with_suffix(".json").read_text())
        assert meta["source"]=="fixture"
        assert len(meta["source_projection_sha256"])==64
        assert meta["bytes"]==out.stat().st_size<=2_000_000
        assert meta["color_space"]==meta["color_primaries"]==meta["color_transfer"]=="bt709" and meta["color_range"]=="tv"
        assert meta["layout"]["overflow"] is False and meta["layout"]["clipped"]==[]
        if w in r.CLUBS:
            assert meta["video_source_version"]==1 and meta["selection_revision"]==1
            assert meta["timezone"]==("Europe/Paris" if w=="team-france-events" else "UTC")
        else:assert meta["rows"]=={"daily":10,"arena":10}
        print("PASS actual standalone fixture render",w)
print("Standalone snapshot render contract qualified; fixture artifacts are not production publications.")
