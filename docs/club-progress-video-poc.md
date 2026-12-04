# Club Progress video proof of concept

External Chess.com embed only; the original widget and all other widgets remain unchanged. V2 public widget settings are used, not UI v3 settings. Dark only, 260x290 CSS px at 2x capture resolution, H.264 MP4, no audio, capped 15 seconds and 2 MB. GIF/WebP animations are decoded and sampled only when a distinct state changes. The workflow renders the existing widget using real live public data, never mock figures.

The GitHub Actions workflow produces club-progress.mp4 and a JSON report. After deployment, open Team > Widgets > Club Progress > Video embed, upload the generated MP4, preview and copy the HTML. This is intentionally a manual publication POC; no cron, no GitHub credentials on the shared host, no visitor-triggered encoding. The admin status shows when the six-hour cache target is exceeded. The public endpoint serves the last good MP4 with byte-range support and an ETag; publication is atomic and keeps the previous file. Unpublishing Club Progress also unpublishes the video. Preview is read-only and cannot publish to production.

Stable URL: https://www.promotetoking.org/server/widgets/public/club-progress-video.php?file=club-progress.mp4

Test initial render, then rerun the workflow and publish a new file without changing the Chess.com post. Verify the browser Network request and ETag, and confirm the visible chart updates. The video itself cannot select a theme or expose chart tooltip targets. Automatic scheduled regeneration is deferred until the end-to-end freshness test succeeds.
