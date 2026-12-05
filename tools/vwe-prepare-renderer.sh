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
# Reuse a digest-pinned upstream FFmpeg binary distribution. Cache only the
# verified archive (never trust an executable restored from cache). The dated
# asset may eventually expire; Ubuntu's signed packages remain the fallback.
ffmpeg_mode=preinstalled
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
probe_ffmpeg() {
    command -v ffmpeg >/dev/null && command -v ffprobe >/dev/null &&
    ffmpeg -v error -y -f lavfi -i color=c=black:s=520x580:r=25 -t 0.2 -c:v libx264 -pix_fmt yuv420p -an -movflags +faststart "$tmp/probe.mp4" &&
    ffprobe -v error -select_streams v:0 -show_entries stream=codec_name,width,height -of json "$tmp/probe.mp4"
}
if ! probe_ffmpeg; then
    archive="$HOME/.cache/p2k-vwe/ffmpeg-8.1.4.tar.xz"
    sha="e832b4561680cc0980dbeac8f02c6dcdb5a1a5f97ae8f9ea689df280603bc826"
    asset="https://github.com/FFmpeg-Builds/FFmpeg-Builds/releases/download/autobuild-2026-12-03-12-48/ffmpeg-n8.1.4-linux64-gpl-8.1.tar.xz"
    mkdir -p "$(dirname "$archive")"
    verified() { test -f "$archive" && printf '%s  %s\n' "$sha" "$archive" | sha256sum --check --status; }
    ffmpeg_mode=static-cache
    if ! verified; then
        rm -f "$archive"
        ffmpeg_mode=static-download
        if curl --fail --location --silent --show-error --proto '=https' --connect-timeout 8 --max-time 40 --output "$archive.part" "$asset"; then
            mv -f "$archive.part" "$archive"
        else
            rm -f "$archive.part"
        fi
    fi
    native_path="$PATH"
    bin="$RUNNER_TEMP/p2k-vwe-ffmpeg"
    mkdir -p "$bin"
    if verified &&
        tar -xJf "$archive" -C "$bin" --strip-components=2 --wildcards '*/bin/ffmpeg' '*/bin/ffprobe' &&
        test -x "$bin/ffmpeg" && test -x "$bin/ffprobe"; then
        export PATH="$bin:$PATH"
        if probe_ffmpeg; then
            printf '%s\n' "$bin" >> "$GITHUB_PATH"
        else
            export PATH="$native_path"
            ffmpeg_mode=apt-fallback
        fi
    else
        if ! verified; then rm -f "$archive"; fi
        ffmpeg_mode=apt-fallback
    fi
    if [ "$ffmpeg_mode" = apt-fallback ]; then
        echo "Static bundle unavailable or incompatible; using Ubuntu signed packages."
        if ! sudo apt-get install -y --no-install-recommends ffmpeg; then
            sudo apt-get update -qq
            sudo apt-get install -y --no-install-recommends ffmpeg
        fi
        probe_ffmpeg
    fi
fi
end=$(date +%s%3N)
printf 'VWE_CHROMIUM_EXECUTABLE=%s\n' "$browser_path" >> "$GITHUB_ENV"
printf 'VWE_SETUP_BROWSER_MODE=%s\n' "$browser_mode" >> "$GITHUB_ENV"
printf 'VWE_SETUP_FFMPEG_MODE=%s\n' "$ffmpeg_mode" >> "$GITHUB_ENV"
printf 'VWE_SETUP_MS=%s\n' "$((end-start))" >> "$GITHUB_ENV"
echo "VWE_SETUP_METRICS browser=$browser_mode ffmpeg=$ffmpeg_mode pip_ms=$((pip_done-start)) browser_ms=$((browser_done-pip_done)) ffmpeg_ms=$((end-browser_done)) total_ms=$((end-start))"
