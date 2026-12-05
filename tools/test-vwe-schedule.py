#!/usr/bin/env python3
import copy
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

s=importlib.util.spec_from_file_location("schedule",Path(__file__).with_name("vwe-schedule.py"))
m=importlib.util.module_from_spec(s);s.loader.exec_module(m)
src=m.sources
HEAD="811237c3485059de43f821cd11e0e103c2acd795"
NOW=1796403000
FIX=json.loads(Path(os.environ["VWE_SOURCE_FIXTURE"]).read_text())["widgets"]

class Projections(unittest.TestCase):
    def test_hall_ignores_nonvisible_rows_and_metadata(self):
        h=FIX["hall-of-fame"]["source"]
        a=src.hall_projection(h["daily"],h["arena"],h["completed"])
        d=copy.deepcopy(h["daily"]);d[0]["extra"]=42;d.append({"rank":6,"username":"other","points":1})
        self.assertEqual(a,src.hall_projection(d,h["arena"],h["completed"]))
        d[0]["points"]+=1
        self.assertNotEqual(a,src.hall_projection(d,h["arena"],h["completed"]))
    def test_trophy_latest_three_and_image_bytes(self):
        t=FIX["trophy-spotlight"]["source"]["records"]
        a=src.trophy_projection(t,lambda u:"a")
        b=copy.deepcopy(t);b[0]["award_page"]="different";b.append({"id":"not-shown"})
        self.assertEqual(a,src.trophy_projection(b,lambda u:"a"))
        self.assertNotEqual(a,src.trophy_projection(b,lambda u:"b"))
    def test_club_ignores_health_timestamps(self):
        r=FIX["club-progress"];v=r["source"];l=copy.deepcopy(v["lppm"])
        a=src.club_projection(r["settings"],v["actual"],l,NOW)
        l["last_attempt"]="changed";l["health"]={"status":"other"}
        l["clubs"][0]["rate_coverage"]={"new":42}
        self.assertEqual(a,src.club_projection(r["settings"],v["actual"],l,NOW))
        l["own"]["points"]+=1
        self.assertNotEqual(a,src.club_projection(r["settings"],v["actual"],l,NOW))
    def test_competition_ignores_acquisition_time_and_roster_order(self):
        v=FIX["competition"]["source"];d=copy.deepcopy(v["green_details"])
        a=src.competition_projection(v,d,NOW)
        for x in d:
            x["oursRatings"]=list(reversed(x["oursRatings"] or []));x["lastVerifiedAt"]= "2026-12-04T16:34:00Z"
        self.assertEqual(a,src.competition_projection(v,d,NOW))
    def test_competition_arena_phase_and_expiration(self):
        v={"items":[],"catalog":[],"arenas":[{"active":True,"name":"Arena","link":"https://www.chess.com/play/arena/1",
            "startAt":NOW+4000,"durationMinutes":60,"timeControl":"3+2","duration":"60m"}]}
        a=src.competition_projection(v,[],NOW)
        b=src.competition_projection(v,[],NOW+401)
        self.assertNotEqual(a["phase_signature"],b["phase_signature"])
        self.assertEqual(a["next_phase_at"],NOW+400)
        self.assertEqual(src.competition_projection(v,[],NOW+7601)["arenas"],[])

class Scheduler(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.q=m.qmod.Queue(Path(self.tmp.name))
        p=self.q.root/"trusted-head";p.write_text(HEAD);p.chmod(0o600)
        self.fp={w:"a"*64 for w in m.DEFAULTS};self.phase="one";self.fail=set()
    def tearDown(self):self.tmp.cleanup()
    def observation(self,reader,w,now,head):
        if w in self.fail:raise src.SourceError("temporary")
        return {"available":True,"fingerprint":self.fp[w],"phase":self.phase if w=="competition" else None}
    def tick(self,n=NOW):
        with patch("time.time",return_value=n):
            return m.schedule(self.q,now=n,reader=object(),observe=self.observation)
    def cfg(self,enabled):
        c=copy.deepcopy(m.DEFAULTS)
        for w in enabled:c[w]["mode"]="enabled"
        m.qmod.put(self.q.root/"schedule-config.json",{"schema":1,"widgets":c})
    def state(self):return m.qmod.load(self.q.root/"schedule-state.json")["widgets"]
    def success(self,j,n=NOW+90):
        j=self.q.get(j["request_id"]);j["status"]="ready"
        j["staged"]={w:{"bytes":1} for w in j["widgets"]}
        j["updated_at"]=n
        m.qmod.put(self.q.jobs/(j["request_id"]+".json"),j)
    def test_observe_only_no_dispatch(self):
        self.assertIsNone(self.tick())
        self.assertEqual(self.q.all(),[])
        self.assertTrue(self.state()["hall-of-fame"]["decision"].startswith("would-generate"))
    def test_observe_simulates_skip_without_staged_baseline(self):
        self.tick()
        self.tick(NOW+1000)
        row=self.state()["hall-of-fame"]
        self.assertEqual(row["decision"],"unchanged")
        self.assertIsNone(row.get("baseline"))
        self.assertIsNone(self.tick(NOW+1001))
        self.cfg(["hall-of-fame"])
        self.assertEqual(self.tick(NOW+1002)["widgets"],["hall-of-fame"])
    def test_postcheck_failure_respects_backoff(self):
        self.cfg(["hall-of-fame"])
        j=self.tick();self.success(j)
        self.fail.add("hall-of-fame")
        self.tick(NOW+100)
        self.assertEqual(self.state()["hall-of-fame"]["decision"],"source-error")
        check=self.state()["hall-of-fame"]["last_check"]
        self.tick(NOW+101)
        self.assertEqual(self.state()["hall-of-fame"]["last_check"],check)
        self.fail.clear()
        self.tick(NOW+401)
        self.assertEqual(self.state()["hall-of-fame"]["baseline"],"a"*64)
    def test_group_due_widgets_and_stable_baseline(self):
        self.cfg(["hall-of-fame","trophy-spotlight"])
        j=self.tick()
        self.assertEqual(set(j["widgets"]),{"hall-of-fame","trophy-spotlight"})
        self.assertEqual(len(self.q.all()),1)
        self.assertIsNone(self.tick(NOW+1))
        self.success(j)
        self.assertIsNone(self.tick(NOW+100))
        self.assertEqual(self.state()["hall-of-fame"]["baseline"],"a"*64)
        self.assertIsNone(self.tick(NOW+1000))
    def test_change_during_generation_is_not_baseline(self):
        self.cfg(["hall-of-fame"])
        j=self.tick()
        self.fp["hall-of-fame"]="b"*64
        self.success(j)
        self.tick(NOW+100)
        self.assertIsNone(self.state()["hall-of-fame"].get("baseline"))
        self.assertEqual(self.state()["hall-of-fame"]["verification"],"changed-during-generation")
        self.assertEqual(self.tick(NOW+1000)["widgets"],["hall-of-fame"])
    def test_source_error_does_not_enqueue(self):
        self.cfg(["hall-of-fame"]);self.fail.add("hall-of-fame")
        self.assertIsNone(self.tick())
        self.assertEqual(self.state()["hall-of-fame"]["decision"],"source-error")
    def test_manual_queue_has_priority(self):
        self.cfg(["hall-of-fame"])
        self.q.create(["competition"],HEAD)
        self.assertIsNone(self.tick())
        self.assertEqual(len(self.q.all()),1)
    def test_phase_transition_bypasses_ordinary_cooldown(self):
        self.cfg(["competition"])
        j=self.tick();self.success(j)
        self.tick(NOW+100)
        self.phase="two";self.fp["competition"]="b"*64
        j=self.tick(NOW+401)
        self.assertEqual(j["schedule"]["competition"]["reason"],"arena-phase-transition")
    def test_blocked_dispatch_never_automatically_repeated(self):
        self.cfg(["hall-of-fame"]);j=self.tick()
        j=self.q.get(j["request_id"]);j["status"]="blocked";self.q.save(j)
        self.assertIsNone(self.tick(NOW+1000))
        self.assertEqual(self.state()["hall-of-fame"]["decision"],"blocked-dispatch-review")
    def test_phase_changes_during_first_generation(self):
        self.cfg(["competition"])
        j=self.tick()
        self.phase="two";self.fp["competition"]="b"*64
        self.success(j)
        j=self.tick(NOW+100)
        self.assertEqual(j["schedule"]["competition"]["reason"],"arena-phase-transition")
    def test_policy_change_is_effective_immediately(self):
        self.tick()
        self.cfg(["hall-of-fame"])
        j=self.tick(NOW+1)
        self.assertEqual(j["widgets"],["hall-of-fame"])
    def test_competition_maximum_refresh(self):
        self.cfg(["competition"]);j=self.tick();self.success(j)
        self.tick(NOW+100)
        j=self.tick(NOW+1900)
        self.assertEqual(j["schedule"]["competition"]["reason"],"maximum-refresh")
if __name__=="__main__":unittest.main(verbosity=2)
