# Standalone cache-only renderer cutover

The event renderer now requests the exact same version-1 video-source snapshots
as the scheduler's standalone projection. It rejects the former cards API and
unversioned or wrong-club responses instead of falling back to on-demand network
acquisition. Event and standings metadata carry the canonical source projection
hash; event metadata also carries the selection revision and snapshot version.
Runner and queue validators require the new contract. Fixture renderings remain
ineligible for production staging.

Qualification uses the actual isolated PHP cache-only snapshot endpoints and
deterministic Chromium/FFmpeg fixtures, not expired Actions artifacts. This is
development-only: existing renderer pin, four P2K schedules, queue, public videos
and physical standalone roots are not changed. Activation still requires a
rollback-isolated scheduler/retention registry, club-scoped administration and
guarded physical-root delivery with real-source qualification.
