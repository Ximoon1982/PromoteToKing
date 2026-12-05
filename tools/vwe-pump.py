#!/usr/bin/env python3
"""Bounded multi-transition driver for the qualified VWE queue (increment 5A)."""
import argparse
import importlib.util
import os
from pathlib import Path
import time

spec = importlib.util.spec_from_file_location('vwe_queue', Path(__file__).with_name('vwe-queue.py'))
queue = importlib.util.module_from_spec(spec)
spec.loader.exec_module(queue)


def connect(root):
    token = root / 'token'
    queue.require(not token.is_symlink() and token.stat().st_uid == os.getuid()
                  and not (token.stat().st_mode & 0o077), 'Token file must be private')
    return queue.GitHub(token.read_text().strip())


def pump(q, budget=40, max_steps=8, connector=connect, monotonic=time.monotonic):
    """Drain immediately eligible transitions, respecting the existing queue lock.

    Never sleep, skip backoff, repeat an uncertain POST, or wait for GitHub.
    Persist each step using the original queue, then release the lock so the
    administration interface can read or enqueue. The outer CRON lock and
    timeout still bound the process. A deadline is checked before each step;
    an individual network operation can extend beyond the soft budget.
    """
    queue.require(1 <= max_steps <= 8 and 1 <= budget <= 45, 'Invalid pump budget')
    start = monotonic()
    count = 0
    reason = 'transition-limit'
    last = None
    while count < max_steps:
        if count and monotonic() - start >= budget:
            reason = 'time-budget'
            break
        try:
            with q.lock():
                jobs = q.all()
                candidates = [j for j in jobs if j['status'] in queue.ACTIVE] or [j for j in jobs if j['status'] == 'queued']
                if not candidates:
                    reason = 'idle'
                    break
                candidate = candidates[0]
                if candidate['next_at'] > time.time():
                    reason = 'waiting-for-next-check'
                    break
                if q.github is None:
                    q.github = connector(q.root)
                before = candidate['status']
                j = q.tick()
                if j is None:
                    reason = 'idle'
                    break
                count += 1
                last = {'request_id': j['request_id'], 'status': j['status'],
                        'staged': len(j['staged']), 'total': len(j['widgets'])}
                print(f"VWE transition {count}/{max_steps}: {before} -> {j['status']} ({last['staged']}/{last['total']} staged)", flush=True)
                queue.view(j)
                # Persist actual completed work separately from the pump heartbeat.
                queue.put(q.root / 'pump-activity.json', {'at': time.time(), 'steps': count,
                          'reason': 'processing', 'last': last})
                if j['status'] not in queue.TERMINAL and j['next_at'] > time.time():
                    reason = 'waiting-for-next-check'
                    break
        except queue.Network as e:
            if str(e) != 'Queue busy; no changes made':
                raise
            reason = 'queue-busy'
            break
    result = {'at': time.time(), 'steps': count, 'reason': reason, 'last': last,
              'elapsed_seconds': round(monotonic() - start, 3)}
    queue.put(q.root / 'pump-activity.json', result)
    print(f"VWE pump: {count} transitions; {reason}; {result['elapsed_seconds']}s", flush=True)
    return result


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', type=Path, default=Path.home()/'.p2k/vwe-github')
    parser.add_argument('--budget', type=float, default=40)
    parser.add_argument('--max-steps', type=int, default=8)
    args = parser.parse_args()
    pump(queue.Queue(args.root), budget=args.budget, max_steps=args.max_steps)


if __name__ == '__main__':
    try:
        main()
    except (queue.Invalid, queue.Network, OSError, KeyError, ValueError) as e:
        print('VWE pump:', str(e)[:1000], flush=True)
        raise SystemExit(1)
