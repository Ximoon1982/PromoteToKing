import importlib.util, io, json, os, tempfile, unittest, zipfile
from pathlib import Path
s=importlib.util.spec_from_file_location("vwe",Path(__file__).with_name("vwe-queue.py"))
m=importlib.util.module_from_spec(s);s.loader.exec_module(m)

HEAD="bc6aee35a30679e33e7f587973bd9421b50cffde"
RID="67e617b9f51c4641b3242c69e5627712"
RUN="47365827822"
WS=["hall-of-fame","competition"]
def zip_bytes(files):
    b=io.BytesIO()
    with zipfile.ZipFile(b,"w",zipfile.ZIP_DEFLATED) as z:
        for n,v in files.items(): z.writestr(n,v)
    return b.getvalue()
def fixture(name):
    p=Path(os.environ["VWE_FIXTURES"])/name
    if p.is_file():return p.read_bytes()
    return zip_bytes({x.name:x.read_bytes() for x in p.iterdir()})
class Mock:
    def __init__(self):self.posts=0;self.ambiguous=False;self.calls=[];self.run=RUN
    def api(self,path,payload=None):
        self.calls.append(path)
        r={"id":int(self.run),"head_sha":HEAD,"head_branch":m.BRANCH,"event":"workflow_dispatch",
           "display_title":"VWE "+RID,"path":".github/workflows/"+m.WORKFLOW,"run_attempt":1,
           "status":"completed","conclusion":"success"}
        if path.endswith("/dispatches"):
            self.posts+=1
            if self.ambiguous:raise m.Network("lost response")
            return {"workflow_run_id":int(self.run)}
        if "/runs?" in path:return {"workflow_runs":[r]}
        if path.endswith("/artifacts?per_page=100"):
            a=[{"id":i,"name":f"vwe-{w}-1","expired":False} for i,w in enumerate(["report"]+WS,1)]
            return {"total_count":len(a),"artifacts":a}
        return r
    def download(self,a):
        return fixture({"vwe-report-1":"report","vwe-hall-of-fame-1":"hall","vwe-competition-1":"competition"}[a["name"]])
class Test(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.root=Path(self.tmp.name);self.mock=Mock()
        self.q=m.Queue(self.root,self.mock)
    def tearDown(self): self.tmp.cleanup()
    def tick(self):
        for j in self.q.all():
            j["next_at"]=0;self.q.save(j)
        return self.q.tick()
    def adopted(self):
        return self.q.create(WS,HEAD,RID,RUN)
    def test_real_artifact_retrieval_and_resume(self):
        self.adopted()
        self.assertEqual(self.tick()["status"],"collecting")
        self.assertIn("report",self.tick())
        j=self.tick();self.assertEqual(len(j["staged"]),1)
        # Reopen state from disk as a new invocation.
        self.q=m.Queue(self.root,self.mock)
        j=self.tick();self.assertEqual(j["status"],"ready");self.assertEqual(len(j["staged"]),2)
        self.assertIsNone(self.tick())
    def test_crash_after_stage(self):
        self.adopted();self.tick();self.tick()
        j=self.q.get(RID);w=WS[0];f=m.validate_widget(fixture("hall"),j,w)
        self.q.stage_widget(j,w,f) # no save, simulating a crash
        j=self.tick();self.assertIn(w,j["staged"])
    def test_corruption(self):
        self.adopted();self.tick();j=self.tick()
        f=m.archive(fixture("hall"));f["hall-of-fame.mp4"]+=b"x"
        with self.assertRaises(m.Invalid):m.validate_widget(zip_bytes(f),j,WS[0])
        f=m.archive(fixture("hall"));x=m.json_bytes(f["manifest.json"]);x["request_id"]="wrong";f["manifest.json"]=m.json_text(x).encode()
        with self.assertRaises(m.Invalid):m.validate_widget(zip_bytes(f),j,WS[0])
        with self.assertRaises(m.Invalid):m.archive(zip_bytes({"../escape":b"x"}))
    def test_wrong_head(self):
        self.q.create(WS,"0"*40,RID,RUN)
        self.assertEqual(self.tick()["status"],"failed")
    def test_dispatch_no_duplicate_on_timeout(self):
        self.mock.ambiguous=True;self.q.create(WS,HEAD,RID)
        self.assertEqual(self.tick()["status"],"dispatching")
        self.assertEqual(self.tick()["status"],"running")
        self.assertEqual(self.mock.posts,1)
    def test_partial_artifact_failure(self):
        self.adopted();self.tick();self.tick()
        old=self.mock.download
        def corrupt(a):
            if a["name"]=="vwe-hall-of-fame-1":return zip_bytes({"manifest.json":b"{}"})
            return old(a)
        self.mock.download=corrupt
        self.tick();j=self.tick()
        self.assertEqual(j["status"],"partial_failure");self.assertIn("competition",j["staged"])
if __name__=="__main__":unittest.main(verbosity=2)
