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

## Increment 4B — rendering preparation optimization
The hosted runner image contains Chrome/Chromium, but the measured ubuntu-26.04 run needed FFmpeg installed. Probe actual binaries, smoke-test the native browser with Playwright, fall back to the existing managed Chromium installation if necessary. Install FFmpeg only if unavailable or libx264/ffprobe missing; avoid recommended extras and refresh apt indices only if needed. Pin the previously qualified Python package versions. Report setup time and browser/FFmpeg modes in the unified report. Existing standalone POC generators default to managed Chromium unless the VWE workflow sets the executable environment variable. Updated checkout v5 and upload-artifact v6 use Node 24. Baseline selective run 47372882522: 44.36s setup, 5.428s Hall rendering and validation, 69s total user-observed run duration. No scheduling, queue schema, publication or application release changes.
