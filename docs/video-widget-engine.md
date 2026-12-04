# Video Widget Engine — Increment 2

Existing qualified production-rendering scripts are invoked sequentially by tools/vwe-generate.py.
One runner installs dependencies once. No production writes or secrets are needed.
Dispatch .github/workflows/p2k-vwe.yml on feature/club-progress-video-poc with inputs
widgets (all or comma-separated exact IDs: club-progress,trophy-spotlight,hall-of-fame,competition)
and request_id (unique ASCII identifier, maximum 96 characters).
On push of this worker/workflow, all four widgets are qualified.

Each success has an independent vwe-<widget>-<run_attempt> artifact with MP4, renderer
metadata, optional previews, and manifest.json. The manifest binds the widget, request
ID, run ID, attempt and exact source commit to byte counts and SHA256 hashes. The
worker checks H264, no audio, fast-start structure, pixel format, 25 fps, dimensions,
duration and <=2 MB. Competition requires complete match data. A failed renderer
never yields a qualified artifact; other widgets continue. vwe-report-<run_attempt>
records all results and elapsed times; partial failures fail the workflow but preserve
qualified independent artifacts. Each renderer is bounded by 240s, job by 22 minutes.
No automatic retry, scheduling, publication, database or production release changes in
this increment. The later P2K consumer must verify the exact expected run, attempt,
request ID, source HEAD, widget and hashes before publishing. Retention 7 days.
Manual dispatch requires registration on main; actual rendering ref is the feature
branch until a future explicitly approved release integration.
