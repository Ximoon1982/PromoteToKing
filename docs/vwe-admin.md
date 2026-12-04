# VWE Increment 4
Admin hub Monitoring > Video Widget Engine. Standalone same-origin page uses
existing Team Points authenticated session and CSRF write client. No production
queue access in candidate preview. The private queue is the Increment 3
installation; configure trusted-head to the exact qualified branch HEAD and
install the optional manual-request pump in that directory. The pump advances
only explicitly queued jobs, never schedules recurring widget generation or
publishes. The admin endpoint does no GitHub network calls or child processes.
A 10-second UI refresh is suppressed when hidden. Real progress is staged
widget count, with current workflow phase and GitHub log link; no invented
within-render percentage. Latest 50 requests shown, all private records retained.
Token expiry is not known to P2K. Last pump heartbeat is operational evidence,
not a new GitHub API authentication check. Preview retrieves verified staged
bytes through authenticated same-origin GET, no public exposure.
One queue lock shared with Python, bounded active requests, no duplicate
pending widgets, retries of failed widgets only. User must install/enable pump
explicitly after promotion. No automatic publication, no automatic scheduling.
