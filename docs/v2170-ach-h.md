# ACH-H — historical concurrent and dependent chronology repair

Standalone operational tool, not a Release Control package. Requires the exact
promoted ACH-G runtime (2.17.0-ead41a489c4e), the qualified ACH-G audit script
beside this script, and a complete stable-current-roster ACH-G JSONL report.

1. With the protected P2K_TP_CONFIG set, call the tool with the promoted app
   path, report path, and a new private work directory, `--stage=base --dry-run`.
2. Review the counts and skipped records inside base/plan.json. Apply only with
   `--stage=base --apply --confirm=APPLY-<base-plan-sha256>`.
3. After base apply completes, call `--stage=meta --dry-run`. This reconstructs
   dependent dates from the actual corrected ledger, not the simulation.
4. Review the independent meta plan, then apply with its own confirmation.
   Re-run the ACH-G audit for verification.

Both plans are limited to candidates in the reviewed complete report. Only
existing exact concurrent candidates may enter base; no possible-only or
bounded awards are granted. Meta may change an existing date/precision or add
a reviewed, independently reproduced exact missing award. Changes in proof,
semantic preimage, or current roster eligibility are skipped. Historic
day-level results retain a day precision and are never treated as exact
timestamps. Original discovery time is preserved.

The work directory contains immutable plans, pre-commit journals and completion
markers; keep it private and retain it. Interrupted operations can resume
with the same confirmation, optionally `--max-batches=N`. If rollback is
necessary, use `--rollback --confirm=ROLLBACK-<stage-plan-sha256>` on meta
first, then base. Rollback restores only journaled changes, including removal
of awards introduced by the meta remediation, and stops on external row drift.
No runtime install, promotion, scheduled maintenance, or shared root changes
are performed by this tool.
