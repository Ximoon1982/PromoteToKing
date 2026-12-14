"""Exercise the actual page over HTTP with isolated OAuth/admin/Green fixtures.
No production credentials, SMTP, or MariaDB used."""
import os, shutil, socket, subprocess, tempfile, time, urllib.parse, urllib.request, urllib.error, re
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]
bootstrap=r'''<?php
namespace P2K\TeamPoints;
class ApiException extends \Exception{public function __construct(public int $httpStatus=403,public string $errorCode='ADMIN_AUTH_FAILED'){}}
class PreviewIsolation{
 static function active():bool{return ($_SERVER['HTTP_X_FIXTURE_PREVIEW']??'')==='1';}
 static function username():string{return 'admin';}
 static function adminReadAuthorized():bool{return self::active();}
}
class OAuthSession{
 static function authenticatedUsername(bool $close=true):string{
  $u=$_SERVER['HTTP_X_FIXTURE_USER']??'';
  if(!$close){$_SESSION=['oauth_csrf'=>'fixture-csrf'];}
  return $u;
 }
 static function assertCsrf(string $v):void{if($v!=='fixture-csrf')throw new ApiException;}
}
class Auth{
 static function enforceSameOrigin():void{if(($_SERVER['HTTP_ORIGIN']??'')!=='http://fixture')throw new ApiException;}
 static function requireBrowserAdminForUser(string $user):string{
  $admin=$_SERVER['HTTP_X_FIXTURE_ADMIN']??'';
  if($admin==='')throw new ApiException(401,'ADMIN_SESSION_REQUIRED');
  if($admin!==$user)throw new ApiException;
  if(($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_SERVER['HTTP_X_P2K_CSRF']??'')!=='fixture-admin-csrf')throw new ApiException;
  session_start();$_SESSION=['p2k_tp_admin_username'=>$admin,'p2k_tp_csrf'=>'fixture-admin-csrf'];return 'fixture-admin-csrf';
 }
}
class Database{
 static function core():\PDO{throw new \RuntimeException('Blue is not the Green database');}
}
'''
green_config=r'''<?php
namespace P2K\Green;
class GreenConfig{
 static function core():\PDO{
  if(($_SERVER['HTTP_X_FIXTURE_GREEN_DOWN']??'')==='1')throw new \RuntimeException('Green unavailable');
  if(($_SERVER['HTTP_X_FIXTURE_PREVIEW']??'')==='1')throw new \RuntimeException('Preview must not open production Green');
  $p=new \PDO('sqlite::memory:');$p->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
  $p->exec("CREATE TABLE p2k_g_players(username_key TEXT,current_member INT);INSERT INTO p2k_g_players VALUES('alpha',1),('beta',1),('admin',1),('former',0)");
  if(($_SERVER['HTTP_X_FIXTURE_LEFT']??'')==='1')$p->exec("UPDATE p2k_g_players SET current_member=0 WHERE username_key='alpha'");
  return $p;
 }
}
'''
with tempfile.TemporaryDirectory() as tmp:
    web=Path(tmp)/"web";web.mkdir()
    for rel in ["api/emailalerts/index.php","server/emailalerts/src/Registry.php","assets/css/emailalerts.css"]:
        dst=web/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    boot=web/"server/team-points/src/bootstrap.php";boot.parent.mkdir(parents=True);boot.write_text(bootstrap)
    green=web/"server/team-points-green/src/GreenConfig.php";green.parent.mkdir(parents=True);green.write_text(green_config)
    with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
    proc=subprocess.Popen(["php","-S",f"127.0.0.1:{port}","-t",str(web)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env={**os.environ,"P2K_PUBLIC_ROOT":str(web)})
    base=f"http://127.0.0.1:{port}/api/emailalerts/"
    def req(user="",admin="",query="",data=None,preview=False,origin="http://fixture",green_down=False,left=False):
        h={"X-Fixture-User":user,"X-Fixture-Admin":admin,"Origin":origin}
        if green_down:h["X-Fixture-Green-Down"]="1"
        if left:h["X-Fixture-Left"]="1"
        if preview:h["X-Fixture-Preview"]="1"
        request=urllib.request.Request(base+query,data=None if data is None else urllib.parse.urlencode(data,doseq=True).encode(),headers=h)
        try:
            with urllib.request.urlopen(request,timeout=10) as r:return r.status,r.read().decode()
        except urllib.error.HTTPError as e:return e.code,e.read().decode()
    try:
        for i in range(50):
            try:req();break
            except OSError:time.sleep(.1)
        assert req()[0]==401
        assert "Save subscription preferences" not in req()[1]
        assert req(query="?name=admin&oauth=1")[0]==401
        assert req("alpha","admin","?admin=1")[0]==403
        assert req("alpha",query="?admin=1")[0]==401
        assert "Reconnect administrator session" in req("alpha",query="?pra_admin=1")[1]
        assert req("admin","admin","?pra_admin=1")[0]==200
        assert req("admin","admin","?admin=1",preview=True)[0]==200
        assert not list(Path(tmp).glob(".p2k-emailalerts-*"))
        admin={"csrf":"fixture-csrf","admin_csrf":"fixture-admin-csrf"}
        assert req("admin","admin","?admin=1",{**admin,"action":"initialize"},True)[0]==403
        assert req("admin","admin","?admin=1",{**admin,"action":"initialize"})[0]==200
        assert "Not initialized" not in req("admin","admin","?admin=1")[1]
        assert "Enrollment is currently paused" in req("alpha")[1]
        assert req("admin","admin","?admin=1",{**admin,"action":"enrollment","enabled":"1"})[0]==200
        data={"csrf":"fixture-csrf","action":"save","revision":"0","frequency":"weekly","category":"league","variants[]":["standard"],"all_times":"1","timezone":"Europe/Paris","consent":"1","email":"private@example.invalid"}
        # Blue deliberately fails; only the separate Green fixture contains the membership table.
        assert req("alpha")[0]==200 and "Save subscription preferences" in req("alpha")[1]
        for user in ("former","unknown"):
            status,body=req(user)
            assert status==403 and "Notification preferences" not in body and "Save subscription preferences" not in body
            assert req(user,data=data)[0]==403
        status,body=req("alpha",green_down=True)
        assert status==503 and "Notification preferences" not in body
        assert req("alpha",data=data,green_down=True)[0]==503
        assert req("alpha",data={**data,"csrf":"wrong"})[0]==403
        assert req("alpha",data=data,origin="http://evil")[0]==403
        assert req("alpha",data=data,preview=True)[0]==403
        status,body=req("alpha",data=data)
        assert status==200 and "Preferences saved" in body and data["email"] not in body,(status,body[:300])
        assert "Pending verification" in req("alpha")[1]
        assert "Pending verification" not in req("beta",query="?user=alpha")[1]
        status,body=req("admin","admin","?admin=1&user=alpha")
        assert status==200 and "alpha — subscription history" in body and "Europe/Paris" in body and data["email"] not in body
        assert req("alpha",left=True)[0]==403
        assert req("alpha",data={**data,"revision":"1","email":""},left=True)[0]==403
        status,body=req("alpha",data={"csrf":"fixture-csrf","action":"unsubscribe"},left=True,green_down=True)
        assert status==200 and "You have unsubscribed" in body and "Notification preferences" not in body
        assert "Unsubscribed" in req("admin","admin","?admin=1&user=alpha")[1]
        print("PASS actual HTTP page: guest and simulated access blocked, real identity and admin-session binding, CSRF/origin, membership, preview isolation, pilot initialization, save, private registry/history and withdrawal")
    finally:proc.terminate();proc.wait(timeout=10)
