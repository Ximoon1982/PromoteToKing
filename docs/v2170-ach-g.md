# 2.17.0 ACH-G — concurrent-game chronology and precision integrity

Promoted baseline: 2.17.0-ddf845380743 (ACH-D); ACH-E and ACH-F were standalone
maintenance/audit tools, not runtime releases. The ACH-F audit found 4,224
concurrent-game records with truncated precision contributing to all 10,259
uncertain dependent thresholds. No increase to database column width, schema
migration, new cron, recovery-plane or physical shared-root change is required.

- The new exact precision is `concurrent-interval` (19 characters; fits the
  actual VARCHAR(24) even under strict SQL). Recognize both historical forms
  `reconstructed-game-interval` and `reconstructed-game-inter` as legacy
  evidence subject to the prospective first-recorded and unstarted/void
  checks. Neither legacy form is promoted to exact chronology merely by
  normalization. Even a current replay of a threshold does not requalify
  its old stored timestamp automatically. A new exact row requires a canonical
  match URL, match provenance and an independently determined first crossing.
- All targets are current canonical members only. Historical alias evidence
  contributes only to a currently eligible identity; former records remain
  intact. No current canonical targets can turn into an unrestricted scan.
- Use two interval sweeps per person over retained started nonvoid boards.
  Verified non-seed completed games with valid dates give both the lower and
  upper timelines. Unknown game ends, including synthetic seeds not yet
  matched to real game evidence, contribute only to the upper timeline;
  a valid finished match bounds missing ends unless contradicted. Missing
  data is not assumed to be indefinitely live in the proven timeline.
  Duplicate canonical boards, overfull boards and conflicting finish
  metadata cannot independently certify a lower interval. Same-second starts
  and ends are one net event, with zero-duration games contributing no peak.
  Exact first-threshold timestamps require identical upper/lower crossing
  times. A bounded later crossing establishes ownership, but no exact date;
  a merely possible crossing cannot grant a new award. Exact and bounded
  results are conditional on retained authoritative board history.
- The member-intelligence concurrency metric uses the same proven lower peak;
  durable earned-tier floors remain in the existing progress system.
- Routine current-member maintenance may grant newly proven awards but
  preserves every existing concurrent record (including legacy dates).
  Previously dated dependent awards remain protected by ACH-D. There is no
  bulk history rewrite performed by installing this candidate.

Standalone `tools/achievement-concurrent-chronology-audit.php` runs read-only
against the qualified ACH-G app with either ACH-D public or ACH-G public.
Use the protected configuration and a fresh report filename, --all or explicit
--users=one,two (maximum 20). It reads the initial current roster in 20-player
batches, revalidates the roster per batch, uses database read-only transactions,
reports departures/joins, no external acquisition. Before promotion is fine.

The report lists each retained or possible concurrent threshold, source
bounds, exact evidence, and candidate replacements only for recognized legacy
or undated existing rows with independently exact evidence no later than their
original first_recorded_at. Dates after original discovery, unsupported
precision/provenance, missing awards, bounded or unsupported rows are reported
separately. No changes written. Simulate only qualified exact corrections to
existing rows in a copied ledger and re-run both breadth ladders then Collector.
No simulated grants or revocations. Its baseline is ACH-G prospective guards
on the existing ledger, not the older ACH-F summary; date candidates whose
upper day bound is clipped by the fixed audit cutoff are labeled separately.
Detailed report includes before/after source fields, discovery/verification
metadata, exact crossing bounds, and dependent replay differences for building
a later independently reviewed dry-run/application/rollback plan.

Qualification: deterministic interval/bounds cases including incomplete boards,
seed rows, duplicates, zero duration and ties; actual strict MariaDB, canonical
aliases, former exclusion, current profile parity, immutable stored records and
read-only simulation; prior ACH-A–F, J, MCA, maintenance and analyzer regressions.
Cumulative Release Control ZIP/preview based on exact ACH-D, only these three
PHP sources and cache stamps changed. Validate in inactive slot and promote
manually after review; never overwrite physical shared root.
