#!/usr/bin/env bash
# Read-only host process sampling. No application actions, no command arguments logged.
set -euo pipefail
DURATION="${1:-330}"
INTERVAL="${2:-5}"
[[ "$DURATION" =~ ^[0-9]{1,4}$ && "$INTERVAL" =~ ^[0-9]{1,2}$ ]] || exit 2
DURATION=$((10#$DURATION)); INTERVAL=$((10#$INTERVAL))
((DURATION>=5 && DURATION<=1200 && INTERVAL>=2 && INTERVAL<=30)) || exit 2
umask 077
OUT="$HOME/p2k-oauth-host-processes-$(date -u +%Y%m%dT%H%M%SZ).csv"
OWNER="$(id -u)"
printf 'utc,total_visible_account_processes,php_named_processes\n' > "$OUT"
end=$((SECONDS+DURATION))
while ((SECONDS<end)); do
  stamp="$(date -u +%FT%TZ)"
  counts="$(ps -U "$OWNER" -o comm= | awk 'NF {total++; if(tolower($1) ~ /php/) php++} END {printf "%d,%d",total,php}')"
  printf '%s,%s\n' "$stamp" "$counts" >> "$OUT"
  sleep "$INTERVAL"
done
printf 'Process samples: %s\n' "$OUT"
