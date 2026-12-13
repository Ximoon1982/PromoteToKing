#!/usr/bin/env python3
"""Exercise real queue and scheduler state recovery without external dispatch."""
import importlib.util, tempfile, time, unittest, copy
from pathlib import Path
from unittest.mock import patch
spec=importlib.util.spec_from_file_location("schedule",Path(__file__).with_name("vwe-schedule.py"))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
qmod=m.qmod
HEAD="a"*40
class Remote:
    def __init__(self):self.runs=[];self.fail=False;self.count=None;self.calls=0
    def api(self,path,payload=None):
        assert payload is None,"Reconciliation must never POST"
        self.calls+=1
        if self.fail:raise qmod.Network("transport")
        assert "created=" in path and "head_sha=" in path
        return {"workflow_runs":self.runs,"total_count":len(self.runs) if self.count is None else self.count}
class ADR(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.root=Path(self.temp.name)/"q";self.remote=Remote();self.q=qmod.Queue(self.root,self.remote)
        self.now=2_000_000_000
        (self.root/"trusted-head").write_text(HEAD);(self.root/"trusted-head").chmod(0o600)
        cfg=copy.deepcopy(m.DEFAULTS)
        for w in cfg:cfg[w]["mode"]="off"
        cfg["competition"]["mode"]="enabled"
        qmod.put(self.root/"schedule-config.json",{"schema":1,"widgets":cfg})
    def tearDown(self):self.temp.cleanup()
    def blocked(self,attempt=0):
        with patch("time.time",return_value=self.now-1200):
            j=self.q.create(["competition"],HEAD,schedule={"competition":{"fingerprint":"old","phase":"past","recovery_attempt":attempt}},render_ref=qmod.RENDER_PREFIX+HEAD)
            j.update(status="blocked",dispatch_started=self.now-1200,last_error="Dispatch uncertain; no automatic redispatch")
            self.q.save(j)
        return j
    def reconcile(self,j,n):
        with self.q.lock():return m.reconcile_dispatch(self.q,self.q.get(j["request_id"]),n)
    def obs(self,*a):return {"available":True,"fingerprint":"new","phase":"now"}
    def test_absence_then_fresh_scheduled_request(self):
        j=self.blocked()
        for i in range(3):
            with patch("time.time",return_value=self.now+i*300):
                new=m.schedule(self.q,now=self.now+i*300,reader=object(),observe=self.obs)
            if i<2:self.assertIsNone(new)
        self.assertIsNotNone(new);self.assertNotEqual(new["request_id"],j["request_id"])
        self.assertEqual(new["schedule"]["competition"]["recovery_of"],j["request_id"])
        self.assertEqual(new["schedule"]["competition"]["fingerprint"],"new")
        self.assertEqual(new["schedule"]["competition"]["recovery_attempt"],1)
        original=self.q.get(j["request_id"]);self.assertEqual(original["status"],"failed")
        self.assertEqual(original["dispatch_recovery"]["state"],"absent-confirmed")
        self.assertEqual(self.remote.calls,3)
    def test_failures_truncation_and_interruption(self):
        j=self.blocked();j=self.reconcile(j,self.now);self.assertEqual(j["dispatch_recovery"]["successful_absence_checks"],1)
        j=self.reconcile(j,self.now+1);self.assertEqual(self.remote.calls,1)
        self.remote.fail=True;j=self.reconcile(j,self.now+300);self.assertEqual(j["dispatch_recovery"]["successful_absence_checks"],0)
        self.remote.fail=False;self.remote.count=101;j=self.reconcile(j,self.now+600);self.assertEqual(j["dispatch_recovery"]["state"],"deferred")
        self.remote.count=None
        for i in range(3):j=self.reconcile(j,self.now+900+i*300)
        self.assertEqual(j["dispatch_recovery"]["state"],"absent-confirmed")
    def test_exact_run_recovered(self):
        j=self.blocked();self.remote.runs=[{"id":123,"head_sha":HEAD,"head_branch":qmod.RENDER_PREFIX+HEAD,"event":"workflow_dispatch","display_title":"VWE "+j["request_id"],"path":".github/workflows/"+qmod.WORKFLOW,"run_attempt":1}]
        j=self.reconcile(j,self.now);self.assertEqual(j["status"],"running");self.assertEqual(j["run_id"],"123")
    def test_conflict_requires_manual_review(self):
        j=self.blocked();self.remote.runs=[{"id":123,"head_sha":"b"*40,"display_title":"VWE "+j["request_id"]}]
        j=self.reconcile(j,self.now);self.assertEqual(j["status"],"blocked");self.assertEqual(j["dispatch_recovery"]["state"],"manual-review")
        j=self.reconcile(j,self.now+99999);self.assertEqual(self.remote.calls,1)
    def test_cooldown(self):
        j=self.blocked(3)
        for i in range(3):j=self.reconcile(j,self.now+i*300)
        self.assertEqual(j["dispatch_recovery"]["state"],"cooldown");until=j["dispatch_recovery"]["cooldown_until"]
        self.reconcile(j,until-1);self.assertEqual(self.remote.calls,3)
        for i in range(3):j=self.reconcile(j,until+i*300)
        self.assertEqual(j["dispatch_recovery"]["state"],"absent-confirmed")
        self.assertEqual(j["dispatch_recovery"]["replacement_attempt"],1)
if __name__=="__main__":unittest.main()
