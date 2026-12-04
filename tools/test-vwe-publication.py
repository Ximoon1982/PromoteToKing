#!/usr/bin/env python3
"""Exercise real staged MP4 publication, rollback guards and priority scheduling."""
import copy, importlib.util, json, os, tempfile, time, unittest
from pathlib import Path
from unittest.mock import patch
def imp(n):
    s=importlib.util.spec_from_file_location(n,Path(__file__).with_name(n+".py"))
    m=importlib.util.module_from_spec(s);s.loader.exec_module(m);return m
m=imp("vwe-schedule")
f=imp("test-vwe-queue")
qmod=m.qmod
NOW=1796403000
HEAD=f.HEAD
RELEASE="test-release"
class Test(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.base=Path(self.temp.name)
        self.root=self.base/"private";self.q=qmod.Queue(self.root)
        self.app=self.base/"app";(self.app/"tools").mkdir(parents=True)
        self.data=self.base/"data";(self.data/"widgets").mkdir(parents=True)
        (self.app/"data").symlink_to(self.data)
        self.marker=self.app/"tools/vwe-release.json"
        qmod.put(self.marker,{"schema":1,"renderer_head":HEAD,"dispatch_ref":"vwe-render/"+HEAD})
        self.state=self.base/"state.json";qmod.put(self.state,{"mode":"slots","public_release":RELEASE})
        self.env=patch.dict(os.environ,{"P2K_VWE_RELEASE_MARKER":str(self.marker),"P2K_VWE_STATE_FILE":str(self.state),"P2K_VWE_PUBLIC_RELEASE":RELEASE})
        self.env.start()
        self.write_selection(1,"123")
        self.fp="a"*64
    def tearDown(self):
        self.env.stop();self.temp.cleanup()
    def write_selection(self,rev,mid):
        qmod.put(self.data/"events-showcase.json",{"revision":rev,"items":[{"matchId":mid,"enabled":True,"urgent":False}],"arenas":[]})
    def cfg(self,enable=True,pub=True):
        c=copy.deepcopy(m.DEFAULTS);c["competition"]["mode"]="enabled" if enable else "observe"
        qmod.put(self.root/"schedule-config.json",{"schema":1,"widgets":c})
        qmod.put(self.root/"publication-config.json",{"schema":1,"widgets":{w:pub and w=="competition" for w in m.DEFAULTS}})
    def obs(self,reader,w,now,head):
        return {"available":True,"fingerprint":self.fp,"phase":"phase" if w=="competition" else None}
    def tick(self,n):
        with patch("time.time",return_value=n):return m.schedule(self.q,now=n,reader=object(),observe=self.obs)
    def row(self):return qmod.load(self.root/"schedule-state.json")["widgets"]["competition"]
    def stage(self):
        # The real artifact report requires the exact historical job identity.
        # Adopt the original run in a mock queue, then apply scheduled metadata.
        self.q.github=f.Mock()
        j=self.q.create(f.WS,HEAD,f.RID,f.RUN)
        j["schedule"]={"competition":{"fingerprint":self.fp,"phase":"phase","publish":True,"selection":m.selection(self.data),"settings":{},"release":RELEASE}}
        j["created_at"]=NOW-100;self.q.save(j)
        # use original fixture mock, whose exception types are irrelevant here
        for _ in range(4):self.q.tick()
        j=self.q.get(f.RID);self.assertEqual(j["status"],"ready")
        return j
    def test_atomic_publication_and_idempotence(self):
        j=self.stage()
        dest=self.data/"widgets/video-poc/competition";dest.mkdir(parents=True)
        p=dest/"competition.mp4";p.write_bytes(b"old")
        os.utime(p,(NOW-500,NOW-500))
        result=m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW)
        self.assertEqual(result["status"],"published")
        self.assertEqual(qmod.sha(p.read_bytes()),j["staged"]["competition"]["sha256"])
        self.assertEqual((dest/"previous.mp4").read_bytes(),b"old")
        result=m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW+1)
        self.assertTrue(result["reused"]);self.assertEqual((dest/"previous.mp4").read_bytes(),b"old")
    def test_newer_manual_upload_wins(self):
        j=self.stage();dest=self.data/"widgets/video-poc/competition";dest.mkdir(parents=True)
        p=dest/"competition.mp4";p.write_bytes(b"manual");os.utime(p,(NOW,NOW))
        self.assertEqual(m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW)["status"],"newer-publication-retained")
        self.assertEqual(p.read_bytes(),b"manual")
    def test_changed_selection_rejects(self):
        j=self.stage();old=m.selection(self.data);self.write_selection(2,"456")
        with self.assertRaises(qmod.Invalid):m.publish(self.q,j,"competition",self.data,old,{},NOW)
        self.assertFalse((self.data/"widgets/video-poc/competition/competition.mp4").exists())
    def test_release_switch_rejects(self):
        j=self.stage();qmod.put(self.state,{"mode":"slots","public_release":"other"})
        with self.assertRaises(qmod.Invalid):m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW)
    def test_corrupted_artifact_rejects(self):
        j=self.stage();p=Path(j["staged"]["competition"]["path"]);p.write_bytes(p.read_bytes()+b"x")
        with self.assertRaises(qmod.Invalid):m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW)
    def test_observe_mode_does_not_dispatch_or_publish(self):
        self.cfg(False,True);self.assertIsNone(self.tick(NOW));self.assertEqual(self.q.all(),[])
    def test_priority_selection_bypasses_cooldown(self):
        self.cfg(True,False);j=self.tick(NOW)
        j["status"]="failed";qmod.put(self.q.jobs/(j["request_id"]+".json"),j)
        self.write_selection(2,"456")
        j=self.tick(NOW+60)
        self.assertEqual(j["schedule"]["competition"]["reason"],"administrative-selection-change")
    def test_unchanged_admin_save_does_not_bypass(self):
        self.cfg(True,False);j=self.tick(NOW)
        j["status"]="failed";qmod.put(self.q.jobs/(j["request_id"]+".json"),j)
        self.write_selection(2,"123")
        self.assertIsNone(self.tick(NOW+60))
    def test_scheduler_publishes_verified_scheduled_artifact(self):
        self.cfg(True,True);j=self.stage()
        self.assertIsNone(self.tick(NOW))
        row=self.row();self.assertEqual(row["verification"],"stable")
        self.assertEqual(row["publication"]["status"],"published")
        p=self.data/"widgets/video-poc/competition/competition.mp4"
        self.assertEqual(qmod.sha(p.read_bytes()),j["staged"]["competition"]["sha256"])
        self.assertIsNone(self.tick(NOW+301))
        self.assertEqual(self.row()["decision"],"unchanged")
    def test_scheduler_rejects_superseded_then_queues_priority(self):
        self.cfg(True,True);j=self.stage()
        # Simulate the recorded observation from when the scheduled job was queued.
        qmod.put(self.root/"schedule-state.json",{"schema":1,"widgets":{"competition":{
            "selection_seen":m.selection(self.data),"auto_publish":True,"last_request":j["request_id"]}}})
        self.write_selection(2,"456")
        replacement=self.tick(NOW)
        self.assertEqual(self.row()["publication"]["status"],"superseded")
        self.assertEqual(replacement["schedule"]["competition"]["reason"],"administrative-selection-change")
        self.assertFalse((self.data/"widgets/video-poc/competition/competition.mp4").exists())
    def test_scheduler_disable_during_generation(self):
        self.cfg(True,False);self.stage()
        self.assertIsNone(self.tick(NOW))
        self.assertEqual(self.row()["publication"]["status"],"disabled-or-release-changed")
        self.assertFalse((self.data/"widgets/video-poc/competition/competition.mp4").exists())
    def test_scheduler_retries_publication_lock(self):
        self.cfg(True,True);j=self.stage()
        dest=self.data/"widgets/video-poc/competition";dest.mkdir(parents=True)
        with m.file_lock(dest/"publish.lock"):
            self.assertIsNone(self.tick(NOW))
            self.assertEqual(self.row()["publication"]["status"],"retry")
            self.assertFalse((dest/"competition.mp4").exists())
        self.assertIsNone(self.tick(NOW+60))
        self.assertEqual(self.row()["publication"]["status"],"published")
    def test_manual_generation_cannot_publish(self):
        j=self.stage();j["schedule"]["competition"]["publish"]=False
        with self.assertRaises(qmod.Invalid):m.publish(self.q,j,"competition",self.data,m.selection(self.data),{},NOW)
    def test_publication_enable_requires_fresh_generation(self):
        self.cfg(True,False);j=self.tick(NOW)
        j["status"]="failed";qmod.put(self.q.jobs/(j["request_id"]+".json"),j)
        self.cfg(True,True)
        fresh=self.tick(NOW+60)
        self.assertTrue(fresh["schedule"]["competition"]["publish"])
        self.assertEqual(fresh["schedule"]["competition"]["reason"],"publication-initial")
if __name__=="__main__":unittest.main(verbosity=2)
