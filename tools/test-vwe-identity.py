#!/usr/bin/env python3
import importlib.util, tempfile, time, unittest
from pathlib import Path

def imp(name):
    s=importlib.util.spec_from_file_location(name,Path(__file__).with_name(name+".py"))
    m=importlib.util.module_from_spec(s);s.loader.exec_module(m);return m
f=imp("test-vwe-queue")
p=imp("vwe-pump")
r=imp("vwe-recover-run")
m=p.queue
class Mock(f.Mock):
    bad=None
    def api(self,path,payload=None):
        data=super().api(path,payload)
        if path=="/actions/runs/"+f.RUN and self.bad:
            data.update(self.bad)
        return data

class Test(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.root=Path(self.tmp.name)
        self.mock=Mock()
        self.q=m.Queue(self.root,self.mock)
    def tearDown(self):self.tmp.cleanup()
    def due(self,**changes):
        j=self.q.get(f.RID);j["next_at"]=0;j.update(changes);self.q.save(j)
    def test_fresh_dispatch_does_not_read_run(self):
        self.q.create(f.WS,f.HEAD,f.RID)
        self.assertEqual(p.pump(self.q)["steps"],1)
        self.assertEqual(self.q.get(f.RID)["status"],"running")
        self.assertEqual(len(self.mock.calls),1)
        self.assertEqual(p.pump(self.q)["steps"],0)
        self.due()
        self.assertEqual(p.pump(self.q)["steps"],4)
        self.assertEqual(self.q.get(f.RID)["status"],"ready")
        self.assertEqual(self.mock.posts,1)
    def test_temporary_title_mismatch_never_collects_unverified(self):
        self.q.create(f.WS,f.HEAD,f.RID)
        p.pump(self.q)
        self.due()
        self.mock.bad={"display_title":"Video Widget Engine"}
        j=self.q.tick()
        self.assertEqual(j["status"],"running")
        self.assertIsNone(j["run_attempt"])
        self.assertIn("display_title",j["last_error"])
        self.assertGreater(j["next_at"],time.time())
        self.mock.bad=None;self.due()
        self.assertEqual(p.pump(self.q)["steps"],4)
        self.assertEqual(self.q.get(f.RID)["status"],"ready")
        self.assertEqual(self.mock.posts,1)
    def test_persistent_mismatch_is_rejected(self):
        self.q.create(f.WS,f.HEAD,f.RID)
        p.pump(self.q)
        self.due(dispatch_started=time.time()-121)
        self.mock.bad={"display_title":"Wrong"}
        j=self.q.tick()
        self.assertEqual(j["status"],"failed")
        self.assertIn("display_title",j["last_error"])
    def test_wrong_head_fails_even_during_grace(self):
        self.q.create(f.WS,"0"*40,f.RID)
        p.pump(self.q);self.due()
        j=self.q.tick()
        self.assertEqual(j["status"],"failed")
        self.assertIn("head_sha",j["last_error"])
    def test_verified_run_attempt_change_rejected(self):
        self.q.create(f.WS,f.HEAD,f.RID,f.RUN)
        self.due(run_attempt="1")
        self.mock.bad={"run_attempt":2}
        j=self.q.tick()
        self.assertEqual(j["status"],"failed")
        self.assertIn("Run attempt changed",j["last_error"])
    def test_recover_original_completed_run(self):
        q=r.qmod.Queue(self.root,self.mock)
        j=q.create(f.WS,f.HEAD,f.RID,f.RUN)
        j.update(status="failed",last_error="Validation failed: Unexpected GitHub run identity")
        q.save(j)
        r.recover(q,f.RID,f.RUN)
        self.assertEqual(q.get(f.RID)["source_head"],f.HEAD)
        self.assertEqual(q.get(f.RID)["status"],"running")
        self.assertEqual(q.get(f.RID)["run_attempt"],"1")
        self.assertEqual(qmod_load(self.root/"identity-recovery"/(f.RID+".json"))["status"],"failed")
        self.assertEqual(p.pump(self.q)["steps"],4)
        self.assertEqual(self.q.get(f.RID)["status"],"ready")
        self.assertEqual(self.mock.posts,0)
    def test_recover_rejects_wrong_remote_identity(self):
        q=r.qmod.Queue(self.root,self.mock)
        j=q.create(f.WS,f.HEAD,f.RID,f.RUN)
        j.update(status="failed",last_error="Validation failed: Unexpected GitHub run identity")
        q.save(j)
        self.mock.bad={"display_title":"Wrong"}
        with self.assertRaises(r.qmod.Invalid):r.recover(q,f.RID,f.RUN)
        self.assertEqual(q.get(f.RID)["status"],"failed")
        self.assertFalse((self.root/"identity-recovery").exists())
def qmod_load(path):return m.load(path)
if __name__=="__main__":unittest.main(verbosity=2)
