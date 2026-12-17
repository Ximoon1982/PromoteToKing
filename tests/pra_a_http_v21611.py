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
  if(!$close){$id=['alpha'=>101,'beta'=>102,'admin'=>103,'former'=>104,'unknown'=>105,'renamed'=>101,'ximoon'=>97178750][$u]??null;$_SESSION=['oauth_csrf'=>'fixture-csrf','oauth_claims'=>['user_id'=>$id]];}
  return $u;
 }
 static function assertCsrf(string $v):void{if($v!=='fixture-csrf')throw new ApiException;}
 static function batchForAuthorizedRequest(array $requests,int $concurrency):array{if(headers_sent()||session_id()!==''||session_status()===PHP_SESSION_ACTIVE)throw new \RuntimeException('OAuth handoff after output or with foreign session ID');if(($_SERVER['HTTP_X_FIXTURE_CLUB_FAIL']??'')==='1')return ['results'=>[['status'=>404,'json'=>null]]];return ['results'=>[['status'=>200,'json'=>['clubs'=>[['@id'=>'https://api.chess.com/pub/club/promote-to-king']]]]]];}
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
  $p->exec("CREATE TABLE p2k_g_players(chess_player_id TEXT UNIQUE,username_key TEXT,current_member INT,account_status TEXT,daily_rating INT,chess960_rating INT,stats_checked_at TEXT);
    INSERT INTO p2k_g_players VALUES('101','alpha',1,'basic',1750,1950,datetime('now')),('102','beta',1,'basic',1300,1500,datetime('now')),('103','admin',1,'basic',1500,1500,datetime('now')),('104','former',0,'basic',1500,1500,datetime('now')),('97178750','ximoon',1,'basic',1750,1750,datetime('now'));
    CREATE TABLE p2k_g_player_aliases(chess_player_id TEXT,username_key TEXT,first_seen_at TEXT);
    INSERT INTO p2k_g_player_aliases SELECT chess_player_id,username_key,'2020-01-01 00:00:00' FROM p2k_g_players;
    CREATE TABLE p2k_g_identity_map(username_key TEXT,chess_player_id TEXT,trusted INT);
    CREATE TABLE p2k_g_state(club_slug TEXT,last_roster_fetch TEXT);
    INSERT INTO p2k_g_state VALUES('promote-to-king',datetime('now'));
    CREATE TABLE p2k_g_matches(match_id INT,web_url TEXT,name TEXT,opponent_name TEXT,opponent_url TEXT,start_epoch INT,rules TEXT,time_control TEXT,max_rating INT,max_rating_state TEXT,last_verified_at TEXT,board_count INT,min_rating INT,min_team_players INT,max_team_players INT,registration_locked INT,club_verified INT,verified_club_slug TEXT,is_void INT,time_class TEXT,index_time_class TEXT,status TEXT,index_bucket TEXT);
    CREATE TABLE p2k_g_match_players(match_id INT,username_key TEXT,is_p2k INT,start_rating INT);
    INSERT INTO p2k_g_matches VALUES(900,'https://www.chess.com/club/matches/900','TCMAC full league','Opponent','',strftime('%s','now')+3600,'chess','86400',1800,'capped',datetime('now'),2,0,2,2,0,1,'promote-to-king',0,'daily','daily','registered','registered');
    INSERT INTO p2k_g_match_players VALUES(900,'p1',1,1300),(900,'p2',1,1400),(900,'q1',0,1500),(900,'q2',0,1600);
    INSERT INTO p2k_g_matches VALUES(901,'https://www.chess.com/club/matches/901','TCMAC optional facts unknown','Opponent','',strftime('%s','now')+7200,'chess','86400',1800,'capped',datetime('now'),2,0,NULL,NULL,0,1,'promote-to-king',0,'daily','daily','registered','registered');
    INSERT INTO p2k_g_match_players VALUES(901,'p1',1,1300),(901,'p2',1,1400),(901,'q1',0,1500),(901,'q2',0,1600);
    ALTER TABLE p2k_g_matches ADD COLUMN registration_roster_hash TEXT;
    UPDATE p2k_g_matches SET opponent_url='https://www.chess.com/club/fixture-opponent';
    CREATE TABLE p2k_g_player_club_snapshots(chess_player_id TEXT PRIMARY KEY,checked_at INT,retry_after INT DEFAULT 0,failures INT DEFAULT 0,last_http_status INT DEFAULT 200);
    CREATE TABLE p2k_g_player_clubs(chess_player_id TEXT,club_slug TEXT,PRIMARY KEY(chess_player_id,club_slug));
    INSERT INTO p2k_g_player_club_snapshots(chess_player_id,checked_at) SELECT chess_player_id,strftime('%s','now') FROM p2k_g_players WHERE current_member=1;
    INSERT INTO p2k_g_player_clubs SELECT chess_player_id,'promote-to-king' FROM p2k_g_players WHERE current_member=1;");
  if(($_SERVER['HTTP_X_FIXTURE_PICKER']??'')==='1'){
   $p->exec("UPDATE p2k_g_matches SET opponent_url='https://www.chess.com/club/philippine-test' WHERE match_id=900; UPDATE p2k_g_matches SET name='Friendly strong lineup',opponent_url='https://www.chess.com/club/strong-test' WHERE match_id=901; UPDATE p2k_g_match_players SET start_rating=1750 WHERE match_id=901 AND is_p2k=1");
   $add=$p->prepare("INSERT INTO p2k_g_matches SELECT ?,?,?, 'Fixture club',?,start_epoch,rules,time_control,max_rating,max_rating_state,last_verified_at,board_count,min_rating,min_team_players,max_team_players,registration_locked,club_verified,verified_club_slug,is_void,time_class,index_time_class,status,index_bucket,NULL FROM p2k_g_matches WHERE match_id=901");
   foreach(range(902,914) as $id)$add->execute([$id,'https://www.chess.com/club/matches/'.$id,'Friendly fixture '.$id,'https://www.chess.com/club/fixture-'.$id]);
   $p->exec("UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id=914; INSERT INTO p2k_g_match_players VALUES(901,'unrated',1,NULL)");
  }
  require_once __DIR__.'/RegistrationRoster.php';
  foreach([900,901] as $id){
   $q=$p->prepare('SELECT username_key,is_p2k,start_rating FROM p2k_g_match_players WHERE match_id=?');$q->execute([$id]);
   $p->prepare('UPDATE p2k_g_matches SET registration_roster_hash=? WHERE match_id=?')->execute([RegistrationRoster::signature($q->fetchAll(\PDO::FETCH_ASSOC)),$id]);
  }
  if(($_SERVER['HTTP_X_FIXTURE_CLUB_STALE']??'')==='1')$p->exec("UPDATE p2k_g_player_club_snapshots SET checked_at=0 WHERE chess_player_id='101'");
  if(($_SERVER['HTTP_X_FIXTURE_RENAMED']??'')==='1')$p->exec("UPDATE p2k_g_players SET username_key='renamed' WHERE chess_player_id='101';INSERT INTO p2k_g_player_aliases VALUES('101','renamed','2020-01-01 00:00:00')");
  if(($_SERVER['HTTP_X_FIXTURE_STALE']??'')==='1')$p->exec("UPDATE p2k_g_state SET last_roster_fetch='2020-01-01 00:00:00'");
  if(($_SERVER['HTTP_X_FIXTURE_LEFT']??'')==='1')$p->exec("UPDATE p2k_g_players SET current_member=0 WHERE username_key='alpha'");
  return $p;
 }
}
'''
with tempfile.TemporaryDirectory() as tmp:
    web=Path(tmp)/"web";web.mkdir()
    for rel in ["api/emailalerts/index.php","server/emailalerts/src/Registry.php","server/emailalerts/src/SmtpCapacity.php","server/emailalerts/src/Performance.php","server/emailalerts/src/DeliveryLane.php","server/emailalerts/src/VerificationWorker.php","server/emailalerts/src/DeliveryStore.php","server/emailalerts/src/SenderStore.php","assets/js/pages/emailalerts-unsubscribe.js","server/emailalerts/src/Identity.php","server/emailalerts/src/Simulation.php","server/emailalerts/src/DigestSimulator.php","server/emailalerts/src/PlanningStore.php","server/emailalerts/src/Planner.php","server/emailalerts/src/PlanningAdmin.php","server/emailalerts/src/MessageRenderer.php","server/emailalerts/src/MessageAssets.php","server/emailalerts/src/MessageImages.php","server/emailalerts/src/MemberReason.php","server/emailalerts/src/VerificationTransport.php","assets/js/pages/emailalerts-verification.js","server/widgets/src/RecruitmentNeed.php","server/widgets/src/RecruitmentRadarGreenReadService.php","server/team-points-green/src/RegistrationRoster.php","server/team-points-green/src/PlayerClubMemberships.php","assets/css/emailalerts.css"]:
        dst=web/rel;dst.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/rel,dst)
    boot=web/"server/team-points/src/bootstrap.php";boot.parent.mkdir(parents=True);boot.write_text(bootstrap)
    green=web/"server/team-points-green/src/GreenConfig.php";green.parent.mkdir(parents=True,exist_ok=True);green.write_text(green_config)
    with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
    # Use the actual public router path helper for the alias, while retaining isolated OAuth/Green.
    router=web/"fixture-router.php"
    router.write_text("<?php define('P2K_PUBLIC_ROUTER_HELPER_ONLY',true); require "+repr(str(ROOT/"PublicRouter.php"))+"; $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH); if(in_array($path,['/emailalerts','/emailalerts/'],true)){require __DIR__.'/'.p2k_public_relative_path($path);return true;} return false;")
    proc=subprocess.Popen(["php","-d","output_buffering=0","-S",f"127.0.0.1:{port}","-t",str(web),str(router)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,env={**os.environ,"P2K_PUBLIC_ROOT":str(web)})
    base=f"http://127.0.0.1:{port}/api/emailalerts/"
    def req(user="",admin="",query="",data=None,preview=False,origin="http://fixture",green_down=False,left=False,renamed=False,stale=False,short=False,club_stale=False,club_fail=False):
        h={"X-Fixture-User":user,"X-Fixture-Admin":admin,"Origin":origin}
        if green_down:h["X-Fixture-Green-Down"]="1"
        if left:h["X-Fixture-Left"]="1"
        if renamed:h["X-Fixture-Renamed"]="1"
        if stale:h["X-Fixture-Stale"]="1"
        if club_stale:h['X-Fixture-Club-Stale']='1'
        if club_fail:h['X-Fixture-Club-Fail']='1'
        if preview:h["X-Fixture-Preview"]="1"
        request=urllib.request.Request((base.replace('/api/emailalerts/','/emailalerts/') if short else base)+query,data=None if data is None else urllib.parse.urlencode(data,doseq=True).encode(),headers=h)
        try:
            with urllib.request.urlopen(request,timeout=10) as r:return r.status,r.read().decode()
        except urllib.error.HTTPError as e:return e.code,e.read().decode()
    try:
        for i in range(50):
            try:req();break
            except OSError:time.sleep(.1)
        assert req()[0]==401
        status,body=req(short=True)
        assert status==401 and 'return=%2Femailalerts%2F' in body
        assert req('admin','admin','?pra_admin=1',preview=True,short=True)[0]==200
        assert req('admin','admin','?pra_admin=1',{'csrf':'fixture-csrf','admin_csrf':'fixture-admin-csrf','action':'initialize'},True,short=True)[0]==403
        assert "Save subscription preferences" not in req()[1]
        assert req(query="?name=admin&oauth=1")[0]==401
        assert req("alpha","admin","?admin=1")[0]==403
        assert req("alpha",query="?admin=1")[0]==401
        assert "Reconnect administrator session" in req("alpha",query="?pra_admin=1")[1]
        assert req("admin","admin","?pra_admin=1")[0]==200
        assert req("admin","admin","?admin=1",preview=True)[0]==200
        assert not list(Path(tmp).glob(".p2k-emailalerts-*"))
        admin={"csrf":"fixture-csrf","admin_csrf":"fixture-admin-csrf"}
        simulator="?pra_admin=1&tab=simulator"
        simulation={**admin,"action":"simulate_digest","username":"ALPHA","frequency":"daily","category":"all","variants[]":["standard","chess960"],"all_times":"1","timezone":"Australia/Perth"}
        assert req("admin","admin",simulator)[0]==200
        assert req("alpha","admin",simulator,simulation)[0]==403
        assert req("admin","admin",simulator,{**simulation,"csrf":"wrong"})[0]==403
        assert req("admin","admin",simulator,{**simulation,"admin_csrf":"wrong"})[0]==403
        assert req("admin","admin",simulator,simulation,origin="http://evil")[0]==403
        assert req("admin","admin",simulator,simulation,preview=True)[0]==403
        st,body=req("admin","admin",simulator,simulation)
        assert st==200 and "Simulation result — alpha" in body and "Your daily recruitment digest" in body and 'sandbox=""' in body and 'srcdoc=' in body, (st,body[:2000])
        assert "No email will be sent" in body and "Plain-text email" in body
        assert "AWST" in body
        st,body=req('admin','admin',simulator,simulation,club_stale=True)
        assert st==200 and 'Club memberships refreshed in Green.' in body and 'srcdoc=' in body
        st,body=req('admin','admin',simulator,simulation,club_stale=True,club_fail=True)
        assert st==200 and 'Club membership acquisition unsuccessful (HTTP 404)' in body and 'recommendations are withheld' in body and 'srcdoc=' not in body
        assert req("admin","admin",simulator,{**simulation,"username":"former"})[0]==400
        assert req("admin","admin",simulator,{**simulation,"username":"unknown"})[0]==400
        assert req("admin","admin",simulator,simulation,stale=True)[0]==400
        assert req("admin","admin",simulator,simulation,green_down=True)[0]==503
        st,body=req("admin","admin",simulator,{**simulation,"category":"friendly"})
        assert st==200 and "No email would be generated" in body and "srcdoc=" not in body
        assert not list(Path(tmp).glob(".p2k-emailalerts-*")), "Simulator must not initialize or access private registry"
        print("PASS G3.4 real admin-only digest simulator for non-subscriber, dual CSRF, live Green eligibility, local time, actual rendering, no private storage or SMTP")
        assert req("admin","admin","?admin=1",{**admin,"action":"initialize"},True)[0]==403
        assert req("admin","admin","?admin=1",{**admin,"action":"initialize"})[0]==200
        assert "Not initialized" not in req("admin","admin","?admin=1")[1]
        overview=req("admin","admin","?pra_admin=1")[1]
        assert 'aria-current="page"' in overview and "Create critical alert" in overview
        assert 'id="pra-subscribers"' not in overview and 'id="pra-delivery-queue"' not in overview and "Initialize private storage" not in overview
        diagnostics=req("admin","admin","?pra_admin=1&tab=diagnostics")[1]
        assert "Read-only host verification diagnostic" in diagnostics and "/usr/bin/php8.5-cli" in diagnostics and "Reconcile membership and aliases" in diagnostics
        assert 'id="pra-subscribers"' not in diagnostics and "Pause enrollment" not in diagnostics
        assert "Read-only host verification diagnostic" not in req("admin","admin","?pra_admin=1&tab=settings")[1]
        assert "Enrollment is currently paused" in req("alpha")[1]
        assert req("admin","admin","?admin=1",{**admin,"action":"enrollment","enabled":"1"})[0]==200
        data={"csrf":"fixture-csrf","action":"save","revision":"0","frequency":"weekly","critical":"1","category":"league","variants[]":["standard"],"all_times":"1","timezone":"Europe/Paris","consent":"1","email":"private@example.invalid"}
        # Blue deliberately fails; only the separate Green fixture contains the membership table.
        assert req("alpha")[0]==200 and "Register and verify email" in req("alpha")[1]
        assert "Save subscription preferences" not in req("alpha")[1]
        assert req("alpha",data=data)[0]==400
        # The production onboarding endpoint refuses registration if protected SMTP is not ready.
        reg={"csrf":"fixture-csrf","action":"register_email","revision":"0","email":"new@example.invalid","consent":"1"}
        assert req("beta",data=reg)[0]==400
        smtp_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $dir=\P2K\EmailAlerts\Registry::privateRoot($argv[1]).'/transport';mkdir($dir,0700);
        file_put_contents($dir.'/smtp.json',json_encode(['host'=>'smtp.example.invalid','port'=>465,'security'=>'tls','username'=>'sender@example.invalid','password'=>'fixture-only','from'=>'sender@example.invalid','verification_enabled'=>true]));chmod($dir.'/smtp.json',0600);'''
        subprocess.check_call(["php","-r",smtp_seed,str(web)])
        assert req("beta",data={**reg,"consent":"0"})[0]==400
        assert req("beta",data=reg,origin="http://evil")[0]==403
        assert req("beta",data=reg,preview=True)[0]==403
        st,body=req("beta",data=reg)
        assert st==200 and "Verification requested automatically" in body and "Verification request: queued" in body and "Save subscription preferences" not in body and reg["email"] not in body
        assert 'data-pra-result="success"' in body and "✓ Registered" in body
        assert req("beta",data={**data,"revision":"1","email":""})[0]==400
        assert req("beta",data=reg)[0]==400
        # Simulate the worker's SMTP acceptance using the real isolated registry.
        token_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $s=\P2K\EmailAlerts\Registry::open($argv[1]);$now=time();$j=$s->claimVerification('@pid:102',$now);
        $s->finishVerification('@pid:102',$j['attempt'],true,$now);echo $j['token'];'''
        token=subprocess.check_output(["php","-r",token_seed,str(web)],text=True)
        st,body=req("beta",data={"csrf":"fixture-csrf","action":"confirm_verification","verification_code":token})
        assert st==200 and "Verified — configure notifications" in body and "Save subscription preferences" in body
        assert 'data-pra-result="success"' in body and "✓ Verified" in body
        assert req("beta",data={**data,"revision":"2","email":""},short=True)[0]==200
        assert 'role="switch" aria-label="Recruitment notifications" aria-checked="true"' in req("beta",short=True)[1]
        assert req("beta",data={**data,"revision":"3","csrf":"wrong"},short=True)[0]==403
        assert req("beta",data={**data,"revision":"3"},origin="http://evil",short=True)[0]==403
        assert 'role="switch" aria-label="Recruitment notifications" aria-checked="true"' in req("beta")[1]
        # Stage a synthetic current, completed digest for the real active fixture.
        # Neither the planning preview nor the held queue can send anything.
        delivery_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $s=\P2K\EmailAlerts\Registry::open($argv[1]);$row=$s->own('@pid:102');$now=time();$l=$s->planning();
        $id=$l->begin('digest',[],'','scheduler',$now);
        $l->commitBatch($id,'','@pid:102',[['record_key'=>'@pid:102','revision'=>$row['revision'],'slot'=>'weekly:fixture','due'=>$now,'status'=>'planned','matches'=>[['matchId'=>'900','name'=>'Fixture']],'reason'=>'fixture','dedupe'=>'@pid:102|weekly:fixture']],0,0,true,$now);
        echo $id;'''
        run=subprocess.check_output(["php","-r",delivery_seed,str(web)],text=True).strip()
        stage={**admin,"action":"delivery_stage","run_id":run,"confirm_delivery":"1"}
        assert req("beta",query="?pra_admin=1",data=stage)[0]==401
        assert req("admin","admin","?pra_admin=1",{**stage,"confirm_delivery":"0"})[0]==400
        assert req("admin","admin","?pra_admin=1",stage,preview=True)[0]==403
        assert req("admin","admin","?pra_admin=1",stage,origin="http://evil")[0]==403
        st,body=req("admin","admin","?pra_admin=1",stage)
        assert st==200 and "1 delivery entries staged and held" in body and "Recruitment delivery queue" in body
        assert "0 delivery entries staged and held" in req("admin","admin","?pra_admin=1",stage)[1]
        link_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $s=\P2K\EmailAlerts\Registry::open($argv[1]);echo $s->unsubscribeLink('@pid:102',$s->own('@pid:102')['revision']);'''
        link=subprocess.check_output(["php","-r",link_seed,str(web)],text=True)
        code=link[-64:]
        st,body=req(query="?unsubscribe=1",green_down=True)
        assert st==200 and "Confirm unsubscribe" in body and code not in body
        assert 'role="switch" aria-label="Recruitment notifications" aria-checked="true"' in req("beta")[1]
        withdraw={"action":"unsubscribe_link","unsubscribe_code":code}
        assert req(query="?unsubscribe=1",data=withdraw,preview=True)[0]==403
        assert req(query="?unsubscribe=1",data=withdraw,origin="http://evil")[0]==403
        assert 'role="switch" aria-label="Recruitment notifications" aria-checked="true"' in req("beta")[1]
        st,body=req(query="?unsubscribe=1",data=withdraw,green_down=True)
        assert st==200 and "You have unsubscribed" in body and code not in body
        assert 'data-pra-result="success"' in body and "✓ Unsubscribed" in body
        replay=req(query="?unsubscribe=1",data=withdraw)[1]
        assert "already been used" in replay and 'data-pra-result="warning"' in replay and "✓ Unsubscribed" not in replay
        assert "Unsubscribed" in req("admin","admin","?pra_admin=1&user=%40pid%3A102")[1]
        assert "Subscription changed" in req("admin","admin","?pra_admin=1&tab=history")[1]
        # Retain earlier pending-preview regressions with an explicit historical fixture.
        # The current web endpoint must never create this pre-E2 configuration-first state.
        seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $s=\P2K\EmailAlerts\Registry::open($argv[1]);$s->save('@pid:101',['frequency'=>'weekly','critical'=>'1','category'=>'league','variants'=>['standard'],'all_times'=>true,'timezone'=>'Europe/Paris','consent'=>'1','email'=>'private@example.invalid','revision'=>'0'],'alpha');'''
        subprocess.check_call(["php","-r",seed,str(web)])
        # Restore the no-SMTP scenario for the original fail-closed regression.
        for cfg in Path(tmp).glob(".p2k-emailalerts-*/transport/smtp.json"):cfg.unlink()
        for user in ("former","unknown"):
            status,body=req(user)
            assert status==(403 if user=="former" else 503) and "Notification preferences" not in body and "Save subscription preferences" not in body
            assert req(user,data=data)[0]==(403 if user=="former" else 503)
        status,body=req("alpha",green_down=True)
        assert status==503 and "Notification preferences" not in body
        assert req("alpha",data=data,green_down=True)[0]==503
        assert req("alpha",data={**data,"csrf":"wrong"})[0]==403
        assert req("alpha",data=data,origin="http://evil")[0]==403
        assert req("alpha",data=data,preview=True)[0]==403
        status,body=req("alpha",data=data)
        assert status==400 and "Verify your email address" in body and data["email"] not in body,(status,body[:300])
        assert "Pending verification" in req("alpha")[1]
        # E1 must remain fail-closed when no private SMTP configuration exists.
        assert "Verification requests are currently paused" in req("alpha")[1]
        vr={"csrf":"fixture-csrf","action":"request_verification"}
        assert req("alpha",data=vr)[0]==400
        assert req("alpha",data=vr,preview=True)[0]==403
        assert req("alpha",data=vr,origin="http://evil")[0]==403
        assert req("alpha",data={"csrf":"fixture-csrf","action":"confirm_verification","verification_code":"a"*64})[0]==400
        assert "Pending verification" not in req("beta",query="?user=%40pid%3A101")[1]
        status,body=req("admin","admin","?admin=1&user=%40pid%3A101")
        assert status==200 and "alpha — subscription history" in body and "Europe/Paris" in body and data["email"] not in body
        assert req("alpha",stale=True)[0]==503
        status,body=req("admin","admin","?pra_admin=1&user=%40pid%3A101",{**admin,"action":"simulate","record_key":"@pid:101"})
        assert status==200 and "TCMAC full league" in body and "Lineup improvement (full team)" in body,(status,body[:400])
        assert "TCMAC optional facts unknown" in body and "Unlimited (default)" in body and "None (default)" in body
        assert "Minimum team size not established" not in body and "Maximum team size not established" not in body
        assert "Exclusion reasons and complete Radar comparison" in body and "Radar priority (same snapshot)" in body
        assert "2 qualifying matches; 0 Radar candidates awaiting verification" in body
        assert data["email"] not in body
        # PRA-C actual administrative forms and gates. The subscriber remains pending.
        assert req("admin","admin","?pra_admin=1",preview=True)[0]==200
        assert "Notification planning" not in req("admin","admin","?pra_admin=1",preview=True)[1]
        assert req("alpha",query="?pra_admin=1",data={**admin,"action":"plan_start","kind":"digest_preview"})[0]==401
        assert req("admin","admin","?pra_admin=1",{**admin,"action":"plan_start","kind":"digest_preview"},preview=True)[0]==403
        assert req("admin","admin","?pra_admin=1",{**admin,"action":"plan_start","kind":"digest_preview"},origin="http://evil")[0]==403
        status,body=req("admin","admin","?pra_admin=1",{**admin,"action":"plan_start","kind":"digest_preview"})
        selected_preview=body.split('id="pra-run-details"',1)[1]
        assert status==200 and "Pending verification — preview only" in selected_preview and "TCMAC full league" in selected_preview and "<strong>Audience preview complete</strong>" in selected_preview and "<strong>Planning complete</strong>" not in selected_preview,(status,selected_preview[:400])
        # PRA-D real preview route: both formats, actual authorization and no private addresses.
        assert body.count("Pending verification — preview only")==1
        digest_run=re.search(r'Planning run #(\d+) · previewed',body).group(1)
        digest_plan=re.search(r'plan_preview=(\d+)',body).group(1)
        q=f"?pra_admin=1&plan_run={digest_run}&plan_preview={digest_plan}"
        assert req("alpha",query=q)[0]==401
        assert req("admin","admin",q,preview=True)[0]==403
        st,preview_html=req("admin","admin",q+"&format=html")
        assert st==200 and "Your weekly recruitment digest" in preview_html and "TCMAC full league" in preview_html and data["email"] not in preview_html,(st,preview_html[:400])
        st,preview_text=req("admin","admin",q+"&format=text")
        assert st==200 and "Your weekly recruitment digest" in preview_text and "TCMAC full league" in preview_text and data["email"] not in preview_text and "<html" not in preview_text,(st,preview_text[:400])
        status,body=req("admin","admin","?pra_admin=1&campaign_select=1")
        assert status==200 and 'name="matches[]" value="900"' in body and 'data-pra-match-picker="1"' in body
        assert 'data-pra-search' in body and 'data-pra-sort' in body and "Preview eligible players" in body
        assert 'id="pra-subscribers"' not in body and "Automatic digest planning" not in body
        status,body=req("admin","admin","?pra_admin=1",{**admin,"action":"plan_start","kind":"critical","matches[]":["900"],"campaign_message":"Join <safe>"})
        assert status==200 and "Authorize &amp; stage (no sending)" in body and "Join &lt;safe&gt;" in body and "Pending verification — preview only" in body,(status,body[:400])
        run_id=re.search(r'Planning run #(\d+) · previewed',body).group(1)
        assert "<h4>Selected matches</h4>" in body and "Audience exclusions and unresolved matches" in body
        critical_plan=re.search(r'plan_preview=(\d+)',body).group(1)
        critical_q=f"?pra_admin=1&plan_run={run_id}&plan_preview={critical_plan}"
        st,critical_html=req("admin","admin",critical_q+"&format=html")
        assert st==200 and "Critical match call" in critical_html and "Join &lt;safe&gt;" in critical_html and data["email"] not in critical_html,(st,critical_html[:400])
        st,critical_text=req("admin","admin",critical_q+"&format=text")
        assert st==200 and "Join <safe>" in critical_text and data["email"] not in critical_text
        assert req("admin","admin","?pra_admin=1",{**admin,"action":"plan_approve","run_id":run_id})[0]==400
        status,body=req("admin","admin","?pra_admin=1",{**admin,"action":"plan_approve","run_id":run_id,"confirm_plan":"1"})
        assert status==200 and "Planning authorized" in body and "Pending verification — preview only" in body and "Planned — delivery disabled" not in body
        assert data["email"] not in body
        status,body=req("admin","admin","?pra_admin=1",{**admin,"action":"plan_cancel","run_id":run_id})
        assert status==200 and "Planning run cancelled" in body and "Administrator cancelled planning run" in body
        assert req("admin","admin",critical_q+"&format=html")[0]==404
        # Editing an unapproved critical preview carries the draft and invalidates that preview.
        st,body=req("admin","admin","?pra_admin=1&tab=critical",{**admin,"action":"plan_start","kind":"critical","matches[]":["900"],"campaign_message":"Draft note"})
        old_run=re.search(r'Planning run #(\d+) · previewed',body).group(1)
        st,body=req("admin","admin",f"?pra_admin=1&tab=critical&plan_run={old_run}&campaign_select=1")
        assert st==200 and 'name="matches[]" value="900" checked' in body and "Draft note" in body
        st,body=req("admin","admin",f"?pra_admin=1&tab=critical&plan_run={old_run}&campaign_select=1",{**admin,"action":"plan_start","kind":"critical","matches[]":["901"],"campaign_message":"Edited note","replace_preview":old_run})
        new_run=re.search(r'Planning run #(\d+) · previewed',body).group(1)
        assert st==200 and new_run!=old_run and "Edited note" in body and "Authorize &amp; stage (no sending)" in body
        assert req("admin","admin","?pra_admin=1",{**admin,"action":"plan_approve","run_id":old_run,"confirm_plan":"1"})[0]==400
        st,body=req("admin","admin",f"?pra_admin=1&tab=critical&plan_run={new_run}",{**admin,"action":"plan_approve","run_id":new_run,"confirm_plan":"1","stage_after_approval":"1"})
        assert st==200 and "Planning authorized" in body and "0 delivery entries staged and held" in body and "No emails generated or sent" in body
        assert req("admin","admin","?pra_admin=1",{**admin,"action":"plan_start","kind":"critical","matches[]":["900"],"replace_preview":new_run})[0]==400
        status,body=req("renamed",renamed=True)
        assert status==200 and "Change email address" in body and "Pending verification" in body and "Save subscription preferences" not in body
        assert "renamed — subscription history" in req("admin","admin","?pra_admin=1&user=%40pid%3A101")[1]
        assert req("alpha",left=True)[0]==403
        assert "Suspended" in req("admin","admin","?pra_admin=1&user=%40pid%3A101")[1]
        assert req("alpha")[0]==200
        assert "Pending verification" in req("alpha")[1]
        assert req("alpha",left=True)[0]==403
        assert req("alpha",data={**data,"revision":"1","email":""},left=True)[0]==403
        status,body=req("alpha",data={"csrf":"fixture-csrf","action":"unsubscribe"},left=True,green_down=True)
        assert status==200 and "You have unsubscribed" in body and "Notification preferences" not in body
        assert "Unsubscribed" in req("admin","admin","?admin=1&user=%40pid%3A101")[1]
        # Actual secured browser POST gates for live authorization. No worker or SMTP.
        subprocess.check_call(["php","-r",smtp_seed.replace("mkdir($dir,0700);","if(!is_dir($dir))mkdir($dir,0700);"),str(web)])
        pilot_seed=r'''require $argv[1].'/server/emailalerts/src/Registry.php';
        $s=\P2K\EmailAlerts\Registry::open($argv[1]);$now=time();$key='@pid:97178750';
        $s->save($key,['frequency'=>'weekly','critical'=>'1','category'=>'league','variants'=>['standard'],'all_times'=>true,'timezone'=>'Europe/Paris','consent'=>'1','email'=>'pilot@example.invalid','revision'=>'0'],'ximoon');
        $s->requestVerification($key,$now);$j=$s->claimVerification($key,$now);$s->finishVerification($key,$j['attempt'],true,$now);$s->confirmVerification($key,$j['token'],$now);'''
        subprocess.check_call(["php","-r",pilot_seed,str(web)])
        q="?pra_admin=1&tab=settings"
        st,body=req("admin","admin",q)
        assert st==200 and "Critical alerts — Paused" in body and "Automatic digests — Paused" in body and "Verified and configured" in body
        control={**admin,"action":"sender_control","channel":"critical","enabled":"1"}
        assert req("admin","admin",q,control)[0]==400
        assert req("admin","admin",q,{**control,"confirm_pilot":"1"},preview=True)[0]==403
        assert req("admin","admin",q,{**control,"confirm_pilot":"1"},origin="http://evil")[0]==403
        assert req("alpha",query=q,data={**control,"confirm_pilot":"1"})[0]==401
        st,body=req("admin","admin",q,{**control,"confirm_pilot":"1"})
        assert st==200 and "Critical alerts — Enabled for pilot" in body and "Automatic digests — Paused" in body
        time.sleep(1.05)
        st,body=req("admin","admin","?pra_admin=1&tab=critical",{**admin,"action":"plan_start","kind":"critical","matches[]":["900"],"campaign_message":"Live pilot fixture"})
        live_run=re.search(r'Planning run #(\d+) · previewed',body).group(1)
        epoch=re.search(r'name="sender_epoch" value="(\d+)"',body).group(1)
        assert st==200 and "Send critical alert" in body and "Eligible pilot recipient" in body and "pilot@example.invalid" not in body
        assert body.index('id="pra-recipient-plans"')<body.index('id="pra-campaign-summary"')
        assert '<details id="pra-other-plans">' in body
        send={**admin,"action":"plan_send","run_id":live_run,"sender_epoch":epoch}
        assert req("admin","admin","?pra_admin=1&tab=critical",send)[0]==400
        assert req("admin","admin","?pra_admin=1&tab=critical",{**send,"confirm_plan":"1","sender_epoch":"-1"})[0]==400
        st,body=req("admin","admin","?pra_admin=1&tab=critical",{**send,"confirm_plan":"1"})
        assert st==200 and "authorized for live pilot delivery to ximoon only" in body and "No email has been sent by this request" in body
        assert req("admin","admin","?pra_admin=1&tab=critical",{**send,"confirm_plan":"1"})[0]==400
        assert req("admin","admin",q,{**admin,"action":"sender_control","channel":"all","enabled":"0"})[0]==200
        assert "Critical alerts — Paused" in req("admin","admin",q)[1]
        production={**admin,"action":"sender_control","channel":"critical","mode":"production"}
        assert req("admin","admin",q,production)[0]==400
        assert req("admin","admin",q,{**production,"confirm_production":"1"})[0]==400
        assert req("admin","admin",q,{**production,"confirm_production":"1","confirm_capacity":"1"},preview=True)[0]==403
        assert req("alpha",query=q,data={**production,"confirm_production":"1","confirm_capacity":"1"})[0]==401
        st,body=req("admin","admin",q,{**production,"confirm_production":"1","confirm_capacity":"1"})
        assert st==200 and "Critical alerts — Production — all qualifying subscribers" in body and "Automatic digests — Paused" in body
        assert req("admin","admin",q,{**admin,"action":"sender_control","channel":"critical","mode":"pilot","pilot_users":"not-a-member","confirm_pilot":"1"})[0]==400
        assert req("admin","admin",q,{**admin,"action":"sender_control","channel":"critical","mode":"pilot","pilot_users":"ximoon","confirm_pilot":"1"})[0]==200
        assert "Critical alerts — Enabled for pilot" in req("admin","admin",q)[1]
        assert "Subscriber schedules" in req("admin","admin","?pra_admin=1&tab=digests")[1]
        assert req("admin","admin",q,{**admin,"action":"sender_control","channel":"all","mode":"paused"})[0]==200
        # G3 capacity is an independent admin workspace and does not change delivery scopes.
        qcap="?pra_admin=1&tab=capacity"
        st,body=req("admin","admin",qcap,short=True)
        assert st==200 and "Capacity &amp; Performance" in body and "Messages accepted by SMTP" in body and "Conservative G2 fallback" in body
        assert "Shared SMTP capacity unavailable" not in body and "fixture-only" not in body and "sender@example.invalid" not in body
        assert "Capacity &amp; Performance" in req("admin","admin","?pra_admin=1&tab=overview")[1]
        assert "pra-capacity-panel" not in req("admin","admin",q)[1]
        cap={**admin,"action":"capacity_configure","mailbox_created":"2020-01-01","admin_ceiling":"400","confirm_ionos":"1","confirm_policy":"1"}
        assert req("admin","admin",qcap,{**cap,"confirm_policy":"0"},short=True)[0]==400
        assert req("admin","admin",qcap,{**cap,"confirm_ionos":"0"},short=True)[0]==400
        assert req("admin","admin",qcap,{**cap,"admin_ceiling":"401"},short=True)[0]==400
        assert req("admin","admin",qcap,{**cap,"mailbox_created":"2099-01-01"},short=True)[0]==400
        assert req("admin","admin",qcap,cap,preview=True,short=True)[0]==403
        assert req("admin","admin",qcap,cap,origin="http://evil",short=True)[0]==403
        assert req("alpha",query=qcap,data=cap,short=True)[0]==401
        assert req("admin","admin",qcap,{**cap,"csrf":"wrong"},short=True)[0]==403
        st,body=req("admin","admin",qcap,cap,short=True)
        assert st==200 and "IONOS capacity policy saved" in body and "400/h" in body and "Maximum reached" in body
        assert "Critical alerts — Paused" in req("admin","admin",q)[1] and "Automatic digests — Paused" in req("admin","admin",q)[1]
        assert req("admin","admin",qcap,{**admin,"action":"capacity_disable","confirm_policy":"1"},short=True)[0]==200
        assert "Conservative G2 fallback" in req("admin","admin",qcap,short=True)[1]
        assert "Candidate preview: no access" in req("admin","admin",qcap,preview=True,short=True)[1]
        print("PASS G3 capacity workspace, admin confirmation, invalid inputs, CSRF, preview isolation, explicit policy and scope preservation")
        print("PASS F independent explicit production authorization, capacity acknowledgement, invalid pilot selection, scope change, schedule monitor and emergency stop")
        print("PASS live HTTP pilot opt-in, independent channels, session/origin/confirmation, fresh preview, single authorization, folded secondary detail and emergency stop")
        print("PASS actual HTTP page: guest and simulated access blocked, real identity and admin-session binding, CSRF/origin, membership, preview isolation, pilot initialization, save, private registry/history and withdrawal")
    finally:proc.terminate();proc.wait(timeout=10)
