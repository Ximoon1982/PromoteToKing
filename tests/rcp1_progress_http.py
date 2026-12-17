"""Verify progress GET authorization and isolation using real PHP HTTP requests."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
ID = "9" * 32

def request(url, cookie=None):
    req = urllib.request.Request(url)
    if cookie:
        req.add_header("Cookie", "P2KTPSESSID=" + cookie)
    try:
        res = urllib.request.urlopen(req, timeout=5)
    except urllib.error.HTTPError as error:
        res = error
    with res:
        return res.status, json.loads(res.read())

def main():
    with tempfile.TemporaryDirectory(prefix="rcp1-http-") as tmp:
        root = Path(tmp) / "root"
        dest = root / "server/release-control/src"
        shutil.copytree(ROOT / "server/release-control/src", dest)
        shutil.copy2(ROOT / "ReleaseControl.php", root / "ReleaseControl.php")
        sessions = Path(tmp) / "sessions"
        sessions.mkdir()
        for token, name in (("x"*26, "ximoon"), ("a"*26, "other-admin"), ("z"*26, "ordinary-user")):
            (sessions/("sess_"+token)).write_text(
                f'p2k_tp_admin_username|s:{len(name)}:"{name}";p2k_tp_expires|i:{int(time.time())+600};p2k_tp_csrf|s:4:"csrf";')
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        env = dict(os.environ, P2K_RELEASE_CONTROL_ADMINS="ximoon,other-admin")
        server = subprocess.Popen(["php","-d",f"session.save_path={sessions}","-S",f"127.0.0.1:{port}","-t",str(root)],
                                  env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            url = f"http://127.0.0.1:{port}/ReleaseControl.php?package_progress="
            for _ in range(50):
                try:
                    assert request(url+ID)[0] == 401
                    break
                except (urllib.error.URLError, ConnectionError):
                    time.sleep(.1)
            else:
                raise RuntimeError("PHP HTTP server unavailable")
            assert request(url+ID,"z"*26)[0] == 403
            assert request(url+ID,"x"*26)[0] == 404
            for stage, count in (("staging",0),("preview",4),("complete",8)):
                subprocess.run(["php","-r",r'require $argv[1]."/server/release-control/src/ReleasePackageUploadInstaller.php"; $i=new P2K\ReleaseControl\ReleasePackageUploadInstaller($argv[1]); $i->recordProgress("ximoon",$argv[2],$argv[3]);',str(root),ID,stage],check=True)
                status, info = request(url+ID,"x"*26)
                assert status==200 and info["completed"]==count and info["stage"]==stage
                assert request(url+ID,"a"*26)[0]==404
                assert request(url+("8"*32),"x"*26)[0]==404
            assert request(url+"../../state.json","x"*26)[0]==404
            print("PASS authenticated live progress GET, read-only actor/upload isolation, and terminal stage")
        finally:
            server.terminate()
            server.wait(timeout=10)

if __name__ == "__main__":
    main()
