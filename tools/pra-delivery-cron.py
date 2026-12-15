#!/usr/bin/env python3
"""Explicit operator cron setup; resolve only the promoted slot, never physical fallback."""
import argparse, os, pathlib, shlex, shutil, subprocess, sys, tempfile, time
TAG = "# P2K PRA DELIVERY G2"
NAME = "pra-delivery-active.py"
RESOLVE = r'''
$c=require $argv[1];
$r=rtrim((string)($c["storage"]["runtime_dir"]??""),"/");
if($r==="")$r=$argv[2]."/data/runtime-v280";
$s=json_decode((string)@file_get_contents($r."/release-control/state.json"),true);
if(!is_array($s))exit(2);
if(($s["mode"]??"")!=="slots")exit(3);
$id=$s["public_release"]??"";
if(!is_string($id)||!preg_match("/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/D",$id))exit(2);
$app=realpath($r."/release-control/runtime-trees/".$id."/app");
if(!$app)exit(2);
$p=$app."/server/emailalerts/bin/delivery.php";
if(!is_file($p))exit(3);
echo $p;
'''
def invoke(args, **kw):
    return subprocess.run(args, timeout=kw.pop("timeout", 10), **kw)
def resolve(root, php):
    config = root / "server/team-points/config/config.local.php"
    if not config.is_file():
        raise RuntimeError("Protected configuration unavailable")
    p = invoke([php, "-d", "display_errors=0", "-r", RESOLVE, str(config), str(root)], capture_output=True, text=True)
    if p.returncode == 3:
        return None
    if p.returncode != 0 or not p.stdout or "\n" in p.stdout:
        raise RuntimeError("Release resolution unavailable")
    script = pathlib.Path(p.stdout)
    if not script.is_file():
        raise RuntimeError("Promoted worker unavailable")
    return script
def read_cron():
    p = invoke(["crontab", "-l"], capture_output=True, env={**os.environ,"LC_ALL":"C"})
    if p.returncode != 0:
        if p.returncode == 1 and b"no crontab for " in p.stderr:
            return b""
        raise RuntimeError("Unable to read existing crontab")
    return p.stdout
def cron_bytes(old, line=None):
    rows = old.splitlines(keepends=True)
    out = b"".join(row for row in rows if not row.rstrip(b"\r\n").endswith(TAG.encode()))
    if line is not None:
        if out and not out.endswith(b"\n"):
            out += b"\n"
        out += line.encode() + b"\n"
    return out
def private_dir():
    d=pathlib.Path.home()/".p2k"
    if d.is_symlink(): raise RuntimeError("Unsafe helper directory")
    d.mkdir(mode=0o700,exist_ok=True)
    if d.stat().st_mode & 0o777 != 0o700: raise RuntimeError("Helper directory must be 0700")
    return d
def atomic_file(path, data, mode):
    if path.is_symlink(): raise RuntimeError("Unsafe helper path")
    fd,tmp=tempfile.mkstemp(prefix=".pra-delivery-",dir=path.parent)
    try:
        with os.fdopen(fd,"wb") as w:
            w.write(data)
            os.fchmod(w.fileno(),mode)
        os.replace(tmp,path)
    finally:
        if os.path.exists(tmp): os.unlink(tmp)
def change_cron(old,new,d):
    if old==new:return
    backup=d/("crontab-before-pra-delivery-"+str(time.time_ns())+".txt")
    atomic_file(backup,old,0o600)
    if read_cron()!=old:raise RuntimeError("Crontab changed during setup")
    p=invoke(["crontab","-"],input=new,capture_output=True)
    if p.returncode!=0:raise RuntimeError("Crontab installation failed")
    if read_cron()!=new:
        raise RuntimeError("Crontab readback differs; backup retained at "+str(backup))
    print("Crontab backup:",backup)
def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("mode",choices=["--install","--remove","--run"],nargs="?")
    # Flags are accepted positionally without argparse treating them as options.
    if len(sys.argv)!=4 or sys.argv[1] not in ("--install","--remove","--run"):
        print("Usage: pra-delivery-cron.py --install|--remove|--run PHYSICAL_ROOT PHP_CLI",file=sys.stderr);return 2
    mode=sys.argv[1];root=pathlib.Path(sys.argv[2]).resolve(strict=True);php=str(pathlib.Path(sys.argv[3]).resolve(strict=True))
    if mode=="--run":
        script=resolve(root,php)
        if script is None:return 0 # rollback to old release; maintenance owns delivery
        env={**os.environ,"P2K_TP_CONFIG":str(root/"server/team-points/config/config.local.php"),"P2K_PUBLIC_ROOT":str(root)}
        p=invoke([php,"-d","display_errors=0","-d","log_errors=0",str(script)],env=env,capture_output=True,timeout=25)
        if p.returncode!=0:raise RuntimeError("Dedicated delivery tick failed")
        print(p.stdout.decode("utf-8","replace").strip()[:256])
        return 0
    d=private_dir();old=read_cron()
    if mode=="--remove":
        change_cron(old,cron_bytes(old),d)
        print("Dedicated PRA schedule removed. Maintenance fallback resumes after heartbeat expiry.")
        return 0
    if resolve(root,php) is None:raise RuntimeError("Promote the PRA-G2 candidate before installing cron")
    helper=d/NAME
    command=[sys.executable,str(helper),"--run",str(root),php]
    if any("%" in x or "\n" in x or "\r" in x for x in command):raise RuntimeError("Unsafe cron argument")
    atomic_file(helper,pathlib.Path(__file__).read_bytes(),0o700)
    line="* * * * * "+" ".join(shlex.quote(x) for x in command)+" >/dev/null 2>&1 "+TAG
    change_cron(old,cron_bytes(old,line),d)
    print("Dedicated PRA schedule installed: every minute. No SMTP sent by installer.")
    return 0
if __name__=="__main__":
    try:sys.exit(main())
    except (OSError,ValueError,RuntimeError,subprocess.SubprocessError):
        print("PRA delivery cron operation failed; check promoted runtime and existing crontab.",file=sys.stderr)
        sys.exit(1)
