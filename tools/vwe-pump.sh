#!/bin/bash
# Advance manually queued requests only. No recurring widget generation.
set -u
umask 077
DIR="$HOME/.p2k/vwe-github"
[ -f "$DIR/vwe-queue.py" ] || exit 1
# One nonblocking queue transition; timeout preserves uncertain-dispatch recovery.
timeout 70s /usr/bin/python3 "$DIR/vwe-queue.py" tick >"$DIR/pump-last.log.new" 2>&1
rc=$?
mv -f "$DIR/pump-last.log.new" "$DIR/pump-last.log"
printf '{"at":%s,"exit":%s}\n' "$(date +%s)" "$rc" >"$DIR/pump.json.new"
mv -f "$DIR/pump.json.new" "$DIR/pump.json"
exit "$rc"
