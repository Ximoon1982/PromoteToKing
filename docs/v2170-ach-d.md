# 2.17.0 ACH-D — current roster and dependent achievement chronology

Baseline: promoted ACH-B 9169785f83cb (ACH-C was a standalone reviewed
historical remediation, not a runtime installation). Release branch history
is preserved. No schema migration, new cron, bulk update, or account deletion.

- Current canonical Core roster is authoritative for achievement maintenance and
  member ownership statistics. A former/closed account that has left the
  roster is excluded from new awards, date repairs, tournament cleanup and MCA
  pruning. Existing records, including j-gc, remain unchanged. Current aliases
  count once; historical aliases remain evidence for a current canonical user.
- Scheduled sweeps select current identities, revalidate pending batches, and
  remember the roster at the sweep start to catch rejoining members even if no
  new game was imported. Targeted and full refreshes use the same guard.
  Empty eligibility never means an unrestricted rebuild. Membership follows
  the stored Core roster; it does not make live Chess.com requests.
- Both public achievement ownership numerator and denominator use one current
  canonical roster snapshot; former owners remain in the lifetime API field
  but are not included in the existing current-member ownership display.
  Former profiles use stored awards only, not dynamic achievement fallbacks.
  General historical player statistics and progress charts are unaffected.
- Replay both breadth ladders from base achievements, then Collector from base
  awards and newly reconstructed breadth; exclude Collector itself. Undated or
  estimated events contribute ownership but not an invented exact date.
  Bounds propagate uncertainty and known day-level evidence. Day-level meta
  dates use the existing UTC noon convention and fit the deployed precision
  column. Previously dated meta awards are protected; an undated current
  award can be enriched when evidence proves the date. Historical date
  remediation requires a separately reviewed plan.
- A missing result match URL may be derived only from its positive canonical
  match ID. No historical change is applied to j-gc.
- Standalone CLI tools/achievement-meta-date-audit.php compares the retained
  eligible ledger against the dependent chronology using read-only database
  transactions. It supports explicit current canonical users, cursor pages,
  or --all --report=NEW_FILE.json; all-mode uses 20-member batches, an initial
  roster snapshot, and reports any membership changes during the audit. It
  reports uncertain and unreconstructed awards rather than deleting them.
  It does not independently replay every underlying historical source.

Qualification: actual MariaDB roster/projection disagreement, former profile,
targeted and full eligibility, queue departure and rejoin, read-only audit and
dated ledger immutability; deterministic meta chronology, earlier ACH-A/B/C,
J, MCA and analyzer regressions, original maintenance tests, and signed
Release Control ZIP/preview. Install in an inactive slot, validate and promote
manually. Do not overwrite the physical shared root.
