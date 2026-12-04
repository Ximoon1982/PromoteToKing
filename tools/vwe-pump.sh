#!/bin/bash
# Advance manually queued requests only. No recurring widget generation.
set -u
umask 077
DIR="$HOME/.p2k/vwe-github"
[ -f "$DIR/vwe-queue.py" ] && [ -f "$DIR/vwe-pump.py" ] || exit 1
# Existing outer CRON lock remains in place. The Python driver releases the
# queue lock between completed transitions. Hard timeout preserves recovery.
timeout 70s /usr/bin/python3 -u "$DIR/vwe-pump.py" --root "$DIR" --budget 40 --max-steps 8 >"$DIR/pump-last.log.new" 2>&1
rc=$?
mv -f "$DIR/pump-last.log.new" "$DIR/pump-last.log"
printf '{"at":%s,"exit":%s}\n' "$(date +%s)" "$rc" >"$DIR/pump.json.new"
mv -f "$DIR/pump.json.new" "$DIR/pump.json"
exit "$rc"
