# ACH-E — guarded one-time correction of reconstructed meta-achievement dates

Production prerequisite: promoted 2.17.0-ddf845380743 (ACH-D). This is
a standalone administrative CLI, not a Release Control payload. No new
website installation, schema, cron, runtime PHP, catalog or ownership change.

Input: a single complete stable-roster JSON report produced by the official
ACH-D achievement-meta-date-audit.php --all --report=... command. The first
production audit covered 4,952 current members and 16,712 achievements:
859 precise-timestamp corrections, 656 single-day corrections, 91
precision-only corrections. No grant, delete, missing-date enrichment,
uncertain-range correction, unrepresented-family correction or former-member
processing is authorized by this increment. A fresh audit may reveal drift;
the plan reports every candidate and skip. Day-level precision remains
day-level, using ACH-D's UTC noon convention.

The CLI checks the full audit format, summary and per-achievement counts,
duplicate identities, stable roster, allowed meta keys, valid timestamp or
single-day bounds, family-specific precision, and unchanged preimage. Its
runtime guard seals the promoted ACH-D AnalyticsBuilder/CareerProgression
bytes and source head. The audit format has no release field, so every planned
operation is independently requalified by the sealed current replay.
Dry run is database read-only. Plan JSON is immutable and SHA-256 confirmed.
At application each batch revalidates the current canonical roster, full
reconstructed bounds and semantic ledger preimage. The maintenance lock,
prepared SQL, transactions, fsync'ed journals, persisted postimage check,
and bounded 20-user work preserve safe resumability. Membership is checked
again immediately before an update; the roster and ledger databases remain
separate. Only earned_at, earned_at_precision, last_verified_at may change.
All source and discovery metadata, unrelated rows, ownership and former
members are protected. Rollback restores exact preimages in reverse order,
even if a corrected user later left; it is an explicit undo of the correction,
not achievement generation. A conflicting row blocks its entire rollback
batch; do not overwrite or manually alter the plan or journal.

Use an explicit protected P2K_TP_CONFIG, the promoted runtime tree, original
audit and a new private work directory. First run --dry-run. Review counts
and copy the printed APPLY-... token exactly. Use --apply --confirm=TOKEN;
optionally --max-batches=N to bound operations and rerun the same command to
resume. Retain the work directory. The tool prints a ROLLBACK-... confirmation
for an explicitly requested rollback. Never rerun ACH-C for this task.
