# 2.17.0 ACH-A — achievement eligibility

Baseline is promoted J (17f73eea3fb3). ACH-A is a narrow correction based on
achievement audit phases 1–5; it does not change any catalogue identities,
thresholds, Fair Play attribution rules, or official score definitions.

- Match and league participation require a non-void, in-progress or finished
  match with known UTC start not later than now. Registered rows are never
  participation, even if their scheduled start passed. All achievement-specific
  participation families and profile fallback/progress use this rule.
- Completed game evidence must belong to a started match, have a valid score
  and an end at/after start, no later than UTC now. Future match result times
  cannot supply finished-match award events. Result ordering remains J.
- Never record an award with a known future timestamp. MCA date-level evidence
  uses the calendar date rather than noon as an exact event timestamp; future
  calendar days are ignored. Tournament events with future finish are ignored.
- Breadth/collector replay excludes ledger evidence dated in the future and
  recognizably prospective or still-unstarted match sources unless supported by
  a current eligible replay. Unknown catalogue keys do not count.
- Existing dated awards are retained under J merge rules. No historic award
  revocation, mass ledger rewrite, forced rebuild, schema change, changes to
  Green/cron, or additional external API calls. Existing prospective awards can
  remain visible pending a controlled historical repair; progress floors
  exclude identifiable prospective evidence. Normal queue processing resumes.
- Public match/registration totals and analyzer remain unchanged. Current
  eligibility is distinct from historical date repair, which belongs to ACH-B
  and later increments.

Qualification: deterministic eligibility test, disposable MariaDB fixture for
actual replay and progress, original J seniority and MCA tests, existing
incremental maintenance and analyzer tests, cumulative ZIP manifest and preview.
Install with Release Control into an inactive preview slot, validate, then promote
manually. Do not copy the candidate over the physical shared root.
