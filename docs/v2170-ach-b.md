# 2.17.0 ACH-B — match-result chronological replay

Baseline: promoted ACH-A (84771f631df2). Preserve exact prior dates and source
metadata; no bulk date correction, deletion, schema migration or new cron.
Only the result-dependent families change: close finishes, winning side,
decisive winners/savers and rivalry turnaround. Match starts retain the ACH-A
eligibility predicate and all existing participation thresholds.

- Replay finished, known outcomes in actual end-time order, then match ID for
  deterministic ties. A rivalry turnaround requires a strictly earlier finished
  loss against the same canonical opponent. Never infer sequence from start order.
- Inconsistent/future finish times and unknown outcomes cannot qualify. Missing
  finish time still supports count-based ownership, but no exact crossing date is
  asserted for that family if any qualifying result is undated. An undated
  possible rivalry history also makes a proven turnaround's date uncertain.
- Existing dated result records are retained verbatim. Existing undated result
  records can acquire date and matching source on ordinary refresh, preserving
  first_recorded_at. Newly qualifying undated thresholds use the existing
  threshold-reconciled display. Legacy count/point values are otherwise unchanged.
- Player progress uses the same result eligibility predicate. Other families,
  including seniority, MCA, tournament, collector and breadth, retain existing
  logic; historical chronological correction of dependent meta dates is deferred.
- Read-only previewMatchResultAchievementDates compares reconstructed result
  awards with the persisted ledger for up to 20 canonical usernames. It reports
  missing award, missing date, date differs, evidence differs, uncertain or not
  reconstructed, plus unchanged counts. Differences are proposals only, not
  revocation or repair commands; incomplete historical sources are possible.
- Standalone tools/achievement-match-result-audit.php runs the comparison using
  SELECT-only queries inside read-only transactions; it supports explicit
  usernames or cursor pages of up to 20 users including ledger-only users.
  Run from CLI against the candidate runtime and production config only after
  checking the route. No external API calls or source writes.

Qualification: deterministic chronological replay, disposable MariaDB replay,
legacy-row immutability, read-only comparison, missing-date enrichment and
idempotence; ACH-A, J, MCA and unchanged analyzer and maintenance checks;
cumulative package manifest, recovery plane and Release Control preview.
Install with Release Control in an inactive slot, validate, then promote manually.
Do not overwrite the physical shared root.
