# P2K 2.16.10 — Pending PDR refinements (no release)

PDR-11–14: allow native scroll chaining on the fixed dashboard's three widget
containers; preserve the expanded Hall list's existing overscroll containment.
No synthetic wheel forwarding, no changes to external widgets or v4.

PDR-15–17: five recommended-match rows in the shared v2/v3/v4 shell now carry
opponent metadata from the existing Match Assistant results. The fixed 20px
logo slot precedes all pills; artwork preserves its proportions. Direct
HTTPS artwork, when present, is preferred; otherwise a single asynchronous
deduplicated batch reads existing opponent profile snapshots (including aliases)
via opponent-icons.php?cache_only=1. The cache-only branch sets the refresh
budget to zero: no Chess.com lookup, repair or database writes. Invalid,
missing or failed images retain a small fallback. The competition tag uses
Friendly, including legacy cached Open labels; Open rating remains unchanged.
Selection, ranking, scores, explanations and full assistant are unchanged.
Mobile pills use slightly tighter spacing to keep representative row heights
from growing. The current version remains 2.16.10. Release packaging and
promotion remain explicitly on hold.

Qualification plan: baseline-versus-current row geometry at 320–1452px;
cached and live recommendation messages; missing/duplicate/invalid and broken
logos; read-only endpoint gateway guard; native wheel and touch gestures over
the three widgets, independent expanded Hall list; all prior PDR regressions.
A cumulative release must include these seven runtime files, update the
changed script/style cache revisions and accept the exact previous 2.16.10
build alongside the earlier accepted baselines.
