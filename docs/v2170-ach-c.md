# ACH-C — guarded historical match-result remediation
Production baseline remains 2.17.0-9169785f83cb (ACH-B). This is a separate
CLI-only administrative maintenance tool, not a Release Control installation,
not a schema migration and not a new cron. No changes to runtime code.

## Scope
The completed original ACH-B audit reported 6,974 players, 8,044 checked
records, 4,607 incorrect dates, 38 missing awards and 85 unreconstructed
awards. Only exact date_differs and missing_award entries in the validated
original audit are candidates. Unreconstructed/uncertain rows, breadth,
collector, seniority and all other domains are excluded. Candidates without
usable authoritative match-source evidence are reported, not corrected.

The audit page sequence, final cursor, audit counts and full summary are
validated. Dry-run replays in scoped read-only transactions; it creates a
sealed immutable plan of stable candidates, records excluded or changed
evidence and prints the exact confirmation token. No SQL writes occur.
Apply requires the exact token, same DB/club, exact hashed ACH-B runtime,
and its public Release Control pointer, checked before each batch. Each
batch contains at most 20 users and acquires the normal achievement
maintenance lock. Core reads use a short independent read-only snapshot;
the analytics transaction locks the current family rows, replays source
evidence, and applies only unchanged plan entries. Dates and source type,
name, URL and precision are updated together; first_recorded_at is
preserved. Missing awards are inserted only if still absent, with a new
first_recorded_at. Normal maintenance convergence is recognized and skipped.

A private fsync'ed per-batch write-ahead journal stores the exact previous
row and desired row before any SQL write, and the resulting rows are
verified before commit. Completion markers follow the commit. Interrupted
batches reconcile against exact before/after images; mixed or externally
modified rows stop safely. Repeated apply skips completed batches.

Rollback requires its separate explicit confirmation token. It processes
journal batches in reverse order, restoring full previous rows or removing
only exact rows inserted by ACH-C. Any row changed since repair causes the
whole affected rollback batch to stop without changes. Rollback and apply
are resumable using --max-batches=N (zero means all). A rollback initiation
permanently blocks reuse of that plan to apply again. Preserve the audit
and independent protected repair directory; no in-place edits.

No database-global snapshot is held; production data can evolve between
batches. A complete new ACH-B read-only audit is required after application.
ACH-C does not rewrite derived breadth/collector dates or undo downstream
awards if rolling back. Those require separate review. No unrelated change.

Qualification against MariaDB exercises dry-run, audit corruption,
confirmation, stable correction and grant, ledger/source drift, already
converged, excluded rows, bounded batches, pre/postcommit restart,
rollback conflicts, exact undo and idempotence; original ACH-A/B, J and MCA
tests unchanged.
