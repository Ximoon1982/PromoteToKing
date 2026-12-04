#!/usr/bin/env python3
"""Exercise the multi-transition driver with the real qualified artifacts."""
import importlib.util
import tempfile
import unittest
from pathlib import Path


def import_file(name):
    spec = importlib.util.spec_from_file_location(name, Path(__file__).with_name(name+'.py'))
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


p = import_file('vwe-pump')
f = import_file('test-vwe-queue')
qmod = p.queue


class Mock(f.Mock):
    def __init__(self):
        super().__init__()
        self.running = False

    def api(self, path, payload=None):
        try:
            r = super().api(path, payload)
        except f.m.Network as e:
            raise qmod.Network(str(e)) from None
        if self.running and path == '/actions/runs/'+f.RUN:
            r.update(status='in_progress', conclusion=None)
        return r


class PumpTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.mock = Mock()
        self.q = qmod.Queue(self.root, self.mock)

    def tearDown(self):
        self.tmp.cleanup()

    def adopt(self):
        return self.q.create(f.WS, f.HEAD, f.RID, f.RUN)

    def due(self):
        j = self.q.get(f.RID)
        j['next_at'] = 0
        self.q.save(j)

    def test_completed_run_drains_all_artifacts(self):
        self.adopt()
        result = p.pump(self.q)
        self.assertEqual(result['steps'], 4)
        self.assertEqual(result['reason'], 'idle')
        self.assertEqual(self.q.get(f.RID)['status'], 'ready')
        self.assertEqual(set(self.q.get(f.RID)['staged']), set(f.WS))
        self.assertEqual(qmod.load(self.root/'pump-activity.json'), result)

    def test_queued_dispatch_once(self):
        self.q.create(f.WS, f.HEAD, f.RID)
        self.assertEqual(p.pump(self.q)['steps'], 1)
        self.assertEqual(self.mock.posts, 1)
        self.assertEqual(self.q.get(f.RID)['status'], 'running')
        calls = len(self.mock.calls)
        self.assertEqual(p.pump(self.q)['steps'], 0)
        self.assertEqual(len(self.mock.calls), calls)
        self.due()
        self.assertEqual(p.pump(self.q)['steps'], 4)
        self.assertEqual(self.q.get(f.RID)['status'], 'ready')

    def test_ambiguous_dispatch_resumes_without_repeat(self):
        self.mock.ambiguous = True
        self.q.create(f.WS, f.HEAD, f.RID)
        self.assertEqual(p.pump(self.q)['steps'], 1)
        self.assertEqual(self.q.get(f.RID)['status'], 'dispatching')
        self.assertEqual(p.pump(self.q)['steps'], 0)
        self.due()
        self.assertEqual(p.pump(self.q)['steps'], 5)
        self.assertEqual(self.mock.posts, 1)
        self.assertEqual(self.q.get(f.RID)['status'], 'ready')

    def test_running_honors_next_at(self):
        self.adopt()
        self.mock.running = True
        self.assertEqual(p.pump(self.q)['steps'], 1)
        calls = len(self.mock.calls)
        self.assertEqual(p.pump(self.q)['steps'], 0)
        self.assertEqual(len(self.mock.calls), calls)
        self.mock.running = False
        self.due()
        self.assertEqual(p.pump(self.q)['steps'], 4)
        self.assertEqual(self.q.get(f.RID)['status'], 'ready')

    def test_step_budget_and_reopen(self):
        self.adopt()
        self.assertEqual(p.pump(self.q, max_steps=2)['reason'], 'transition-limit')
        self.assertEqual(self.q.get(f.RID)['status'], 'collecting')
        self.q = qmod.Queue(self.root, self.mock)
        self.assertEqual(p.pump(self.q)['steps'], 2)
        self.assertEqual(self.q.get(f.RID)['status'], 'ready')

    def test_time_budget(self):
        self.adopt()
        clock = iter([0., 50., 50.])
        result = p.pump(self.q, budget=40, monotonic=lambda: next(clock))
        self.assertEqual(result['steps'], 1)
        self.assertEqual(result['reason'], 'time-budget')
        self.assertEqual(p.pump(self.q)['steps'], 3)

    def test_idle_without_token(self):
        self.q.github = None
        result = p.pump(self.q, connector=lambda root: self.fail('idle opened connection'))
        self.assertEqual(result['steps'], 0)
        self.assertEqual(result['reason'], 'idle')

    def test_corrupt_one_widget_preserves_other(self):
        self.adopt()
        old = self.mock.download
        self.mock.download = lambda a: f.zip_bytes({'manifest.json':b'{}'}) if a['name']=='vwe-hall-of-fame-1' else old(a)
        p.pump(self.q)
        j = self.q.get(f.RID)
        self.assertEqual(j['status'], 'partial_failure')
        self.assertEqual(set(j['staged']), {'competition'})


if __name__ == '__main__':
    unittest.main(verbosity=2)
