#!/usr/bin/env python3
"""VWE worker: selected existing renderers, independent qualification and artifacts."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone

WIDGETS = {
    "club-progress": (520, 580),
    "trophy-spotlight": (520, 760),
    "hall-of-fame": (520, 1020),
    "competition": (520, 1280),
}
TOOLS = Path(__file__).resolve().parent
LIMIT = 2_000_000

def now():
    return datetime.now(timezone.utc).isoformat()

def write_json(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2, allow_nan=False) + "\n", encoding="utf-8")

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def validate_mp4(path, widget):
    size = path.stat().st_size
    if not 32 <= size <= LIMIT:
        raise ValueError(f"Invalid MP4 size: {size}")
    raw = path.read_bytes()
    boxes = {}
    offset = 0
    while offset < len(raw):
        if len(raw) - offset < 8:
            raise ValueError("Truncated MP4 header")
        n = int.from_bytes(raw[offset:offset+4], "big")
        kind = raw[offset+4:offset+8]
        if n < 8 or offset+n > len(raw):
            raise ValueError("Invalid MP4 box")
        if offset == 0 and kind != b"ftyp":
            raise ValueError("Missing MP4 file type")
        if kind in (b"ftyp", b"moov", b"mdat"):
            if kind in boxes:
                raise ValueError("Duplicate MP4 box")
            boxes[kind] = offset
        offset += n
    if not all(k in boxes for k in (b"ftyp", b"moov", b"mdat")) or boxes[b"moov"] >= boxes[b"mdat"]:
        raise ValueError("MP4 is not fast-start")
    info = json.loads(subprocess.check_output(
        ["ffprobe", "-v", "error", "-show_streams", "-show_format", "-of", "json", str(path)], timeout=15))
    streams = info["streams"]
    if len(streams) != 1:
        raise ValueError("Expected exactly one silent video stream")
    s = streams[0]
    duration = float(info["format"]["duration"])
    if (s["codec_name"] != "h264" or s["codec_type"] != "video"
        or (s["width"], s["height"]) != WIDGETS[widget]
        or s["pix_fmt"] != "yuv420p" or s["r_frame_rate"] != "25/1"
        or not 0 < duration <= 15.1):
        raise ValueError("Unexpected video format")
    if widget == "hall-of-fame" and abs(duration-2) > .05:
        raise ValueError("Unexpected Hall of Fame duration")
    return {"bytes": size, "sha256": sha(path), "duration_seconds": duration,
            "width": s["width"], "height": s["height"], "codec": "h264", "fps": 25}

def selection(raw):
    parts = raw.split(",")
    if raw == "all":
        return list(WIDGETS)
    if not parts or len(set(parts)) != len(parts) or any(p not in WIDGETS for p in parts):
        raise ValueError("Invalid widget selection")
    return parts

def run_renderer(widget, dest):
    env = dict(os.environ, VWE_OUTPUT=str(dest / (widget + ".mp4")), PYTHONUNBUFFERED="1")
    proc = subprocess.Popen([sys.executable, "-u", str(TOOLS / ("generate-" + widget + "-video.py"))],
                            env=env, start_new_session=True)
    try:
        if proc.wait(timeout=240) != 0:
            raise RuntimeError(f"Renderer exit {proc.returncode}")
    except BaseException:
        try:
            os.killpg(proc.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        proc.wait()
        raise

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--widgets", required=True)
    parser.add_argument("--request-id", required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    widgets = selection(args.widgets)
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,95}", args.request_id):
        raise ValueError("Invalid request ID")
    output = args.output.resolve()
    output.mkdir(parents=True, exist_ok=False)
    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=TOOLS, text=True).strip()
    run_id = os.environ.get("GITHUB_RUN_ID", "local")
    attempt = os.environ.get("GITHUB_RUN_ATTEMPT", "1")
    identity = {"schema": 1, "request_id": args.request_id, "source_head": revision,
                "run_id": run_id, "run_attempt": attempt}
    report = {**identity, "requested_widgets": widgets, "started_at_utc": now(), "results": {},
              "environment": {"browser": os.environ.get("VWE_SETUP_BROWSER_MODE", "default"),
                              "ffmpeg": os.environ.get("VWE_SETUP_FFMPEG_MODE", "default"),
                              "setup_ms": int(os.environ.get("VWE_SETUP_MS", "0"))}}
    started = time.monotonic()
    for i, widget in enumerate(widgets, 1):
        print(f"::group::VWE {i}/{len(widgets)} {widget}", flush=True)
        ts = time.monotonic()
        result = {"status": "failed", "started_at_utc": now()}
        try:
            with tempfile.TemporaryDirectory(prefix="vwe-", dir=output) as temp:
                staging = Path(temp)
                run_renderer(widget, staging)
                video = staging / (widget + ".mp4")
                metadata = staging / (widget + ".json")
                details = json.loads(metadata.read_text(encoding="utf-8"))
                validated = validate_mp4(video, widget)
                if details.get("bytes") != validated["bytes"]:
                    raise ValueError("Renderer metadata size mismatch")
                if widget == "competition" and details.get("complete_match_details") is not True:
                    raise ValueError("Incomplete competition data")
                if not details.get("generated_at_utc"):
                    raise ValueError("Missing renderer timestamp")
                files = []
                for p in sorted(staging.iterdir()):
                    if not p.is_file() or p.is_symlink() or p.suffix not in (".mp4", ".json", ".png"):
                        raise ValueError("Unexpected renderer output")
                    if p.stat().st_size > 2_000_000:
                        raise ValueError("Oversized renderer output")
                    files.append({"name": p.name, "bytes": p.stat().st_size, "sha256": sha(p)})
                manifest = {**identity, "widget": widget, "status": "qualified",
                            "qualified_at_utc": now(), "video": validated, "files": files}
                write_json(staging / "manifest.json", manifest)
                target = output / widget
                staging.rename(target)
                result.update(status="qualified", video=validated, artifact=f"vwe-{widget}-{attempt}",
                              renderer_seconds=details.get("generation_seconds"))
        except Exception as exc:
            result["error"] = str(exc)[:1000]
            print(f"Widget {widget} failed: {exc}", flush=True)
        result["elapsed_seconds"] = round(time.monotonic()-ts, 3)
        report["results"][widget] = result
        print(f"VWE {i}/{len(widgets)} {widget}: {result['status']} ({result['elapsed_seconds']}s)", flush=True)
        print("::endgroup::", flush=True)
        write_json(output / "report.json", report)
    report["finished_at_utc"] = now()
    report["elapsed_seconds"] = round(time.monotonic()-started, 3)
    report["status"] = "qualified" if all(r["status"] == "qualified" for r in report["results"].values()) else "partial_failure"
    write_json(output / "report.json", report)
    print(json.dumps(report, ensure_ascii=False), flush=True)
    return 0 if report["status"] == "qualified" else 1

if __name__ == "__main__":
    sys.exit(main())
