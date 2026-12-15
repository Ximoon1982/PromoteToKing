#!/usr/bin/env python3
"""Real promoted-slot resolution and isolated crontab command, no production cron/SMTP."""
import json, os, pathlib, shutil, subprocess, sys, tempfile
ROOT=pathlib.Path(__file__).resolve().parents[1]
SCRIPT=ROOT/"tools/pra-delivery-cron.py"
PHP=shutil.which("php")
assert PHP
with tempfile.TemporaryDirectory() as t:
    d=pathlib.Path(t);home=d/"home";home.mkdir();root=d/"physical";root.mkdir();bin=d/"bin";bin.mkdir()
    crontab=d/"crontab.txt";original=b"MAILTO=test@example.invalid\n3-59/5 * * * * /existing-maintenance\n* * * * * /existing-analytics\n";crontab.write_bytes(original)
    fake=bin/"crontab"
    fake.write_text("#!/bin/sh\ncase \"$1\" in -l) cat \"$PRA_TEST_CRON\";; -) cat > \"$PRA_TEST_CRON\";; *) exit 2;; esac\n");fake.chmod(0o700)
    env={**os.environ,"HOME":str(home),"PATH":str(bin)+os.pathsep+os.environ["PATH"],"PRA_TEST_CRON":str(crontab)}
    cfg=root/"server/team-points/config/config.local.php";cfg.parent.mkdir(parents=True)
    cfg.write_text("<?php return ['storage'=>['runtime_dir'=>"+repr(str(root/"runtime"))+"]];")
    ctrl=root/"runtime/release-control";active=ctrl/"runtime-trees/active/app/server/emailalerts/bin";active.mkdir(parents=True)
    marker=d/"called";(active/"delivery.php").write_text("<?php file_put_contents("+repr(str(marker))+",getenv('P2K_TP_CONFIG')); echo '{\"status\":\"idle\"}';")
    state=ctrl/"state.json";state.write_text(json.dumps({"mode":"slots","public_release":"active","candidate_release":"preview"}))
    def call(mode,script=SCRIPT,ok=True):
        p=subprocess.run([sys.executable,str(script),mode,str(root),PHP],env=env,capture_output=True,timeout=20)
        assert (p.returncode==0)==ok,(mode,p.stdout,p.stderr)
    call("--install");after=crontab.read_bytes()
    assert after.startswith(original) and after.count(b"# P2K PRA DELIVERY G2")==1 and not marker.exists()
    helper=home/".p2k/pra-delivery-active.py";assert helper.stat().st_mode&0o777==0o700
    call("--install");assert crontab.read_bytes()==after
    call("--run",helper);assert marker.read_text()==str(cfg);marker.unlink()
    old=ctrl/"runtime-trees/old/app";old.mkdir(parents=True);state.write_text(json.dumps({"mode":"slots","public_release":"old"}))
    call("--run",helper);assert not marker.exists()
    state.unlink();call("--run",helper,ok=False);assert not marker.exists()
    call("--remove",helper);assert crontab.read_bytes()==original
    assert all(p.stat().st_mode&0o777==0o600 for p in (home/".p2k").glob("crontab-before-*"))
print("PASS G2 idempotent cron install/removal, preserves other schedules, promoted slot only, rollback no-op")
