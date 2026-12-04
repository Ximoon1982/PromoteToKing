#!/usr/bin/env python3
import hashlib, importlib.util, json, os, tempfile, unittest
from pathlib import Path
from unittest.mock import patch
def imp(n):
    spec=importlib.util.spec_from_file_location(n,Path(__file__).with_name(n+".py"))
    mod=importlib.util.module_from_spec(spec);spec.loader.exec_module(mod);return mod
l=imp("vwe-release-launcher")
q=imp("vwe-queue")
A="a"*40
B="b"*40
def dump(p,v):
    p.parent.mkdir(parents=True,exist_ok=True)
    p.write_text(json.dumps(v))
def slot(control,head,renderer=None):
    rid="2.16.3-"+head[:12];s=control/"releases"/rid;r=control/"runtime-trees"/rid
    tools=r/"app/tools";tools.mkdir(parents=True)
    rows=[]
    if renderer:
        for name in l.FILES:
            b=json.dumps({"schema":1,"renderer_head":renderer,"dispatch_ref":"vwe-render/"+renderer}).encode() if name=="vwe-release.json" else ("# "+name+" "+head).encode()
            (tools/name).write_bytes(b);rows.append(f"{l.sha(b)}\t{len(b)}\tcopy\ttools/{name}\n")
    raw="".join(rows).encode();h=l.sha(raw)
    dump(s/"meta/slot.json",{"release_id":rid,"source_head":head,"sealed":True,"manifest_sha256":h})
    (s/"meta/manifest.tsv").write_bytes(raw);(s/"meta/SEALED").write_text(h)
    dump(r/"meta/runtime.json",{"release_id":rid,"slot_manifest_sha256":h})
    return {"mode":"slots","public_release":rid,"public_source_head":head,"public_manifest_sha256":h}

class Test(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.root=Path(self.tmp.name);self.control=self.root/"control"
        self.a=slot(self.control,A,A);self.b=slot(self.control,B,A)
        self.old=slot(self.control,l.LEGACY_HEAD)
        self.private=self.root/"private";self.private.mkdir(mode=0o700)
        (self.private/"jobs").mkdir(mode=0o700)
        (self.private/"vwe-pump.sh").write_bytes(b"old")
        (self.private/"trusted-head").write_text("c"*40+"\n")
    def tearDown(self):self.tmp.cleanup()
    def state(self,s):dump(self.control/"state.json",s)
    def test_preview_not_selected_and_release_rollback(self):
        self.state({**self.a,"candidate_release":self.b["public_release"]})
        self.assertEqual(l.select(self.control)["public_head"],A)
        self.state(self.b);self.assertEqual(l.select(self.control)["public_head"],B)
        self.assertEqual(l.select(self.control)["renderer_head"],A)
        self.state(self.a);self.assertEqual(l.select(self.control)["public_head"],A)
    def test_manifest_corruption_fails_closed(self):
        self.state(self.a)
        p=self.control/"runtime-trees"/self.a["public_release"]/"app/tools/vwe-queue.py";p.write_text("changed")
        with self.assertRaisesRegex(ValueError,"checksum"):l.select(self.control)
    def test_install_and_legacy_rollback(self):
        self.state(self.a);l.install(self.private,self.control,A)
        a,env,args=l.command(self.private)
        self.assertIn(self.a["public_release"],args[3])
        self.assertEqual(env["P2K_VWE_PUBLIC_RELEASE"],self.a["public_release"])
        self.assertEqual((self.private/"vwe-pump.sh.before-release-launcher").read_bytes(),b"old")
        self.state(self.old)
        a,env,args=l.command(self.private)
        self.assertEqual(a["mode"],"legacy")
        self.assertEqual(env["P2K_VWE_LEGACY_HEAD"],A)
        self.assertIn("legacy-worker/vwe-pump.py",args[3])
        self.assertNotIn("P2K_VWE_RELEASE_MARKER",env)
        self.state(self.a);l.install(self.private,self.control,A)
    def test_pending_dispatch_prevents_migration(self):
        self.state(self.a);dump(self.private/"jobs/x.json",{"status":"queued"})
        with self.assertRaisesRegex(ValueError,"Pending dispatch"):l.install(self.private,self.control,A)
        self.assertFalse((self.private/"launcher.json").exists())
    def test_invalid_public_path(self):
        self.state({**self.a,"public_release":"../candidate"})
        with self.assertRaises(ValueError):l.select(self.control)
    def test_ref_identity_exact(self):
        job={"source_head":A,"dispatch_ref":"vwe-render/"+A,"run_id":"123","request_id":"abc","run_attempt":None}
        run={"id":123,"head_sha":A,"head_branch":"vwe-render/"+A,"event":"workflow_dispatch","display_title":"VWE abc","path":".github/workflows/p2k-vwe.yml","run_attempt":1}
        queue=q.Queue(self.private)
        queue.identify_run(job,run)
        self.assertEqual(job["run_attempt"],"1")
        with self.assertRaises(q.Invalid):queue.identify_run(job,{**run,"head_sha":B})
        with self.assertRaises(q.Invalid):q.dispatch_ref({**job,"dispatch_ref":"vwe-render/"+B})
    def test_legacy_queued_pin_before_post(self):
        class Mock:
            def api(self,path,payload=None):
                self.payload=payload;return {"workflow_run_id":123}
        mock=Mock();queue=q.Queue(self.private,mock);j=queue.create(["hall-of-fame"],A)
        with patch.dict(os.environ,{"P2K_VWE_LEGACY_HEAD":A}):
            got=queue.tick()
        self.assertEqual(got["dispatch_ref"],"vwe-render/"+A)
        self.assertEqual(mock.payload["ref"],"vwe-render/"+A)
if __name__=="__main__":unittest.main(verbosity=2)
