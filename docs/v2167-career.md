# 2.16.7 MAD / MPG / RPM

MAD replaces the faulty delete-before-replay MCA achievement path with a
transactional reconciled replay. Authoritative dates and sources are corrected
in place; first-recorded timestamps and unchanged rows are preserved. Pruning
is scoped to players represented by a complete published MCA projection and
occurs only after replay. A mismatch or write failure retains old MCA rows and
does not advance the repair cursor. The existing maintenance worker performs
one resumable 20-player-batch repair of all published MCA players, including
those whose source watermark was already advanced. No new cron or data
reacquisition. Prior timestamps that cannot be substantiated are not invented.

MPG adds complete recorded MCA career bars and cumulative progression below
the existing daily graph. Both use stored game/arena events, canonical
identities, inactive-month gaps and reconciliation against published totals.
Undated points remain in the total but are not given an invented chart date.
Approximate event dates and uncertain rank chronology are labelled.

RPM reuses the exact PYR recap chess-piece silhouettes, collision-aware
positions, and zoom/reset interaction. The original points-bearing badge is
displayed only on hover, tap or keyboard focus with rank name, earned date,
threshold and points at promotion. The plotted curve uses actual dated
cumulative points; the marker connector indicates its true position.
Read-only rank evidence can fill a missing public Live rank date pending
persistent repair; it never writes during profile access.

The cumulative Release Control installer retains all PYR12 changes and
the existing pinned VWE renderer, queue and data. Standalone club rollout
is excluded. Preview, then promote explicitly. Verify the achievement
maintenance status as the bounded repair converges.
