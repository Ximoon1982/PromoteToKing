#!/usr/bin/env python3
import importlib.util,os,tempfile,unittest
from pathlib import Path
from unittest.mock import patch
spec=importlib.util.spec_from_file_location("schedule",Path(__file__).with_name("vwe-schedule.py"))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m);qmod=m.qmod
NOW=1800000000;DAY=86400;HEAD="a"*40
class Test(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.base=Path(self.temp.name)
        self.q=qmod.Queue(self.base/"private")
        self.tools=self.base/"app/tools";self.tools.mkdir(parents=True)
        self.marker=self.tools/"vwe-release.json"
        qmod.put(self.marker,{"schema":1,"renderer_head":HEAD,"dispatch_ref":"vwe-render/"+HEAD})
        self.data=self.base/"data";(self.data/"widgets").mkdir(parents=True)
        (self.tools.parent/"data").symlink_to(self.data)
        self.public=self.base/"state.json";qmod.put(self.public,{"mode":"slots","public_release":"release"})
        self.env=patch.dict(os.environ,{"P2K_VWE_RELEASE_MARKER":str(self.marker),"P2K_VWE_STATE_FILE":str(self.public),"P2K_VWE_PUBLIC_RELEASE":"release"})
        self.env.start()
    def tearDown(self):
        self.env.stop();self.temp.cleanup()
    def job(self,rid,days,w="competition",status="ready",stage=True,schedule=False,parent=None):
        j=self.q.create([w],HEAD,rid,parent=parent,schedule={w:{"fingerprint":"x"}} if schedule else None)
        j.update(created_at=NOW-days*DAY,updated_at=NOW-days*DAY,status=status)
        if stage:
            p=self.q.stage/rid/w;p.mkdir(parents=True)
            for n,b in ((w+".mp4",b"1234"),(w+".json",b"{}"),("manifest.json",b"{}")):(p/n).write_bytes(b)
            if w=="competition":(p/"competition-league.png").write_bytes(b"png")
            j["staged"][w]={"path":str(p/(w+".mp4")),"bytes":4,"sha256":qmod.sha(b"1234")}
        qmod.put(self.q.jobs/(rid+".json"),j)
        return j
    def run_gc(self,now=NOW,**kwargs):return m.maintain_retention(self.q,now=now,**kwargs)
    def exists(self,rid,w="competition"):return (self.q.stage/rid/w/(w+".mp4")).exists()
    def test_keep_recent_and_latest_three_and_preserve_outcome(self):
        for i,days in enumerate((5,4,3,2,.1)):self.job("j"+str(i),days)
        s=self.run_gc()
        self.assertEqual(s["status"],"complete")
        self.assertEqual(s["removed_stage_groups"],2)
        self.assertEqual(s["reclaimed_bytes"],22)
        self.assertEqual(s["storage"]["mp4_bytes"],12)
        self.assertEqual(s["storage"]["png_bytes"],9)
        self.assertEqual(s["storage"]["staged_bytes"],33)
        self.assertEqual(s["storage"]["history_files"],5)
        for i in range(5):self.assertEqual(self.exists("j"+str(i)),i>=2)
        self.assertEqual(self.q.get("j0")["status"],"ready");self.assertIn("competition",self.q.get("j0")["staged"])
        self.assertEqual(self.run_gc(NOW+60),s)
    def test_all_recent_kept_even_beyond_three(self):
        for i in range(5):self.job("j"+str(i),.5)
        self.assertEqual(self.run_gc()["removed_stage_groups"],0)
    def test_latest_three_per_widget_even_after_90_days(self):
        for w in m.DEFAULTS:
            for i in range(4):self.job(w+str(i),100-i,w)
        s=self.run_gc()
        self.assertEqual(s["removed_stage_groups"],4);self.assertEqual(s["removed_history"],4)
        self.assertEqual(len(self.q.all()),12)
    def test_pending_publication_and_blocked_protected(self):
        self.job("pending",100,schedule=True);self.job("blocked",100,status="blocked")
        for i in range(4):self.job("j"+str(i),5-i)
        qmod.put(self.q.root/"schedule-state.json",{"schema":1,"widgets":{"competition":{"verify":{"request_id":"pending"},"settled_request":"pending","blocked_request":"blocked"}}})
        s=self.run_gc();self.assertTrue(self.exists("pending"));self.assertTrue(self.exists("blocked"));self.assertEqual(s["removed_history"],0)
    def test_unreconciled_latest_scheduled_protected(self):
        self.job("pending",100,schedule=True)
        for i in range(4):self.job("j"+str(i),10-i)
        self.run_gc();self.assertTrue(self.exists("pending"))
    def test_active_defers(self):
        self.job("active",100,status="collecting")
        for i in range(4):self.job("j"+str(i),10-i)
        s=self.run_gc();self.assertEqual(s["next_at"],0);self.assertTrue(self.exists("j0"))
    def test_history_retry_chain_preserved(self):
        self.job("parent",100,status="failed",stage=False)
        self.job("child",1,status="failed",stage=False,parent="parent")
        self.job("expired",100,status="failed",stage=False)
        s=self.run_gc();self.assertEqual(s["removed_history"],1)
        self.assertEqual({j["request_id"] for j in self.q.all()},{"parent","child"})
    def test_old_retry_chain_expired(self):
        self.job("parent",103,status="failed",stage=False)
        self.job("child",102,status="failed",stage=False,parent="parent")
        self.assertEqual(self.run_gc()["removed_history"],2)
    def test_interrupted_history_cleanup_cannot_reenable_parent_retry(self):
        self.job("parent",103,status="failed",stage=False)
        self.job("child",102,status="failed",stage=False,parent="parent")
        first=self.run_gc(max_removals=1)
        self.assertEqual(first["status"],"running")
        self.assertFalse((self.q.jobs/"parent.json").exists())
        self.assertTrue((self.q.jobs/"child.json").exists())
        final=self.run_gc(NOW+60)
        self.assertEqual(final["removed_history"],2)
        self.assertEqual(self.q.all(),[])
    def test_no_follow_symlink_or_unknown_file(self):
        self.job("unsafe",100);self.job("unknown",99)
        for i in range(3):self.job("j"+str(i),5-i)
        target=self.base/"do-not-delete";target.write_bytes(b"safe")
        (self.q.stage/"unsafe/competition/competition-league.png").unlink()
        (self.q.stage/"unsafe/competition/competition-league.png").symlink_to(target)
        (self.q.stage/"unknown/competition/unexpected.txt").write_text("safe")
        s=self.run_gc();self.assertEqual(s["removed_stage_groups"],0)
        self.assertEqual(target.read_bytes(),b"safe");self.assertEqual(s["storage"]["unsafe_entries"],1)
        self.assertEqual(len(s["warnings"]),2)
    def test_orphan_and_published_never_deleted(self):
        p=self.q.stage/"orphan/competition";p.mkdir(parents=True);(p/"competition.mp4").write_bytes(b"orphan")
        d=self.data/"widgets/video-poc/competition";d.mkdir(parents=True)
        for name in ("competition.mp4","previous.mp4"):(d/name).write_bytes(b"live")
        s=self.run_gc();self.assertEqual(s["storage"]["staged_bytes"],6);self.assertEqual(s["storage"]["published_bytes"],4);self.assertEqual(s["storage"]["previous_bytes"],4)
        self.assertEqual((p/"competition.mp4").read_bytes(),b"orphan")
        self.assertEqual((d/"previous.mp4").read_bytes(),b"live")
    def test_batch_continuation(self):
        for i in range(6):self.job("j"+str(i),10-i)
        s=self.run_gc(max_removals=1);self.assertEqual(s["status"],"running");self.assertEqual(s["removed_stage_groups"],1)
        s=self.run_gc(NOW+60);self.assertEqual(s["status"],"complete");self.assertEqual(s["removed_stage_groups"],3)
    def test_release_switch_fails_closed(self):
        self.job("old",100)
        for i in range(3):self.job("j"+str(i),5-i)
        qmod.put(self.public,{"mode":"slots","public_release":"other"})
        with self.assertRaises(qmod.Invalid):self.run_gc()
        self.assertTrue(self.exists("old"))
if __name__=="__main__":unittest.main(verbosity=2)
