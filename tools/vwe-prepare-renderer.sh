#!/bin/bash
# Fast path uses the hosted runner's Chrome. Retain the qualified Playwright
# browser installation as fallback when the native browser fails preflight.
set -euo pipefail
start=$(date +%s%3N)
echo "=== VWE rendering environment probe ==="
python3 --version
for cmd in google-chrome google-chrome-stable chromium chromium-browser ffmpeg ffprobe; do
    if path=$(command -v "$cmd"); then
        printf '%s: %s\n' "$cmd" "$path"
        "$path" --version 2>/dev/null | head -n 1 || true
    else
        echo "$cmd: not installed"
    fi
done
# Match the packages from the previously qualified VWE run.
python3 -m pip install --break-system-packages 'playwright==1.65.3' 'Pillow==13.0.0' 'greenlet==3.5.6'
pip_done=$(date +%s%3N)
browser_mode=playwright
browser_path=""
for cmd in google-chrome google-chrome-stable chromium chromium-browser; do
    if path=$(command -v "$cmd"); then
        if VWE_TEST_BROWSER="$path" python3 - <<'PY'
import os
from playwright.sync_api import sync_playwright
with sync_playwright() as pw:
    with pw.chromium.launch(executable_path=os.environ["VWE_TEST_BROWSER"], args=["--no-sandbox"], timeout=15000) as browser:
        page=browser.new_page(viewport={"width":260,"height":290},device_scale_factor=2)
        page.set_content("<html><body><svg width='100' height='80'><rect width='100' height='80' fill='red'/></svg></body></html>")
        assert page.locator("svg rect").count()==1
        assert page.screenshot().startswith(b"\x89PNG\r\n\x1a\n")
        print("Preinstalled Chromium-compatible browser smoke test PASS:",browser.version)
PY
        then
            browser_mode=preinstalled
            browser_path="$path"
            break
        fi
    fi
done
if [ "$browser_mode" = playwright ]; then
    echo "Preinstalled browser unavailable or incompatible; using qualified fallback."
    python3 -m playwright install --with-deps chromium
fi
browser_done=$(date +%s%3N)
ffmpeg_mode=preinstalled
if ! command -v ffmpeg >/dev/null || ! command -v ffprobe >/dev/null || ! ffmpeg -hide_banner -encoders 2>/dev/null | grep -qE 'libx264[[:space:]]'; then
    ffmpeg_mode=installed
    # Avoid an unconditional apt index update. If the hosted indices are stale,
    # retry after refreshing them. Do not install recommended extras.
    if ! sudo apt-get install -y --no-install-recommends ffmpeg; then
        sudo apt-get update -qq
        sudo apt-get install -y --no-install-recommends ffmpeg
    fi
fi
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
ffmpeg -v error -f lavfi -i color=c=black:s=520x580:r=25 -t 0.2 -c:v libx264 -pix_fmt yuv420p -an -movflags +faststart "$tmp/probe.mp4"
ffprobe -v error -select_streams v:0 -show_entries stream=codec_name,width,height -of json "$tmp/probe.mp4"
end=$(date +%s%3N)
printf 'VWE_CHROMIUM_EXECUTABLE=%s\n' "$browser_path" >> "$GITHUB_ENV"
printf 'VWE_SETUP_BROWSER_MODE=%s\n' "$browser_mode" >> "$GITHUB_ENV"
printf 'VWE_SETUP_FFMPEG_MODE=%s\n' "$ffmpeg_mode" >> "$GITHUB_ENV"
printf 'VWE_SETUP_MS=%s\n' "$((end-start))" >> "$GITHUB_ENV"
echo "VWE_SETUP_METRICS browser=$browser_mode ffmpeg=$ffmpeg_mode pip_ms=$((pip_done-start)) browser_ms=$((browser_done-pip_done)) ffmpeg_ms=$((end-browser_done)) total_ms=$((end-start))"
