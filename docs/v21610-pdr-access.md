# P2K 2.16.10 — PDR visitor access and motto

Shared Dashboard v2/v3/v4 guest view shows only Trophy Spotlight and Club
Progress alongside existing sign-in personal and recommendation panels.
Restrict Hall of Fame and Insights navigation, including direct route aliases,
browser history and unresolved authentication. No member-only PDR iframe
requests before a real OAuth session; remove those frames on logout. The v4
editor and persisted layouts are available only after login; logout rebuilds
the original shared shell. No change to public embed/API authorization or
standalone external widgets. The legacy v1 tool router has no Insights or
Hall of Fame tab; it receives the branding update only. All four views use
"More than a game, more than a club." No schema, cron or acquisition changes.
