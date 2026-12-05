# VWE Increment 3 — private staging queue

Standalone Python 3 standard-library CLI, no extra packages. Install under the
existing private ~/.p2k/vwe-github directory beside token (0600).
No public code, scheduled task, MP4 publication or release modification.

Commands: enqueue --widgets <IDs> --source-head <full trusted SHA>;
adopt <dispatch JSON> --source-head <full trusted SHA>; tick; status;
retry <request-id> --source-head <full trusted SHA>.
Each tick does one bounded state transition and exits. File lock serializes
invocations. Atomic JSON state survives interruption. A lost POST response is
reconciled by exact request title and branch, never blindly re-dispatched.
Bounded read retries, explicit terminal failure and up to 3 manual attempts
for failed widgets only. Blocked requests need operator investigation.
The expected SHA is deliberately supplied by the operator, not inferred from
an untrusted artifact or silently updated when the feature branch advances.
An already dispatched run may be adopted with its own original source SHA.

ZIP retrieval does not forward the GitHub token to storage. Bounded archive
sizes, safe flat member names, exact run/attempt/request/SHA identity, checksums,
report/manifest agreement and fast-start MP4 structure are validated.
Codec, dimensions and frame rate are attested by the already-qualified external
worker; no local ffprobe is installed. No extraction to a public directory.
Private staged files are retained for review; no automatic deletion yet.
A failed or ambiguous operation cannot overwrite any published video.
The future publication increment must recheck the staged SHA and freshness.

Test fixture run 47365827822 is the user's selective dispatch. Test workflow
retrieves its existing artifacts (retention 7 days); the local test accepts
extracted fixtures or zip files named report, hall, competition. A future test
run after expiration needs new qualified fixtures. No production token in CI.
