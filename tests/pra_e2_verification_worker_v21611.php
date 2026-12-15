<?php
declare(strict_types=1);
// Isolated fixture driver for the loopback SMTP test; never contacts Chess.com.
use P2K\EmailAlerts\{Registry,VerificationWorker};
$root=$argv[1];$action=$argv[2];$runtime=$root.'/runtime';
$app=$runtime.'/release-control/runtime-trees/fixture/app';
require $app.'/server/emailalerts/src/VerificationWorker.php';
putenv('P2K_TP_CONFIG='.$root.'/server/team-points/config/config.local.php');
function must(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL worker '.$why);}
if($action==='seed'){
    $s=Registry::initialize($root);$s->setEnrollment(true,'admin');
    $dir=Registry::privateRoot($root).'/transport';mkdir($dir,0700);
    $cfg=['host'=>'smtp.pra.test','port'=>465,'security'=>'tls','username'=>'fixture-user','password'=>'fixture-password','from'=>'sender@example.invalid','verification_enabled'=>true];
    file_put_contents($dir.'/smtp.json',json_encode($cfg));chmod($dir.'/smtp.json',0600);
    $db=new PDO('sqlite:'.$root.'/green.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE p2k_g_state(club_slug TEXT,last_roster_fetch TEXT);
    INSERT INTO p2k_g_state VALUES('promote-to-king',datetime('now'));
    CREATE TABLE p2k_g_players(chess_player_id TEXT,username_key TEXT,current_member INTEGER,account_status TEXT,daily_rating INTEGER,chess960_rating INTEGER,stats_checked_at TEXT);
    CREATE TABLE p2k_g_player_aliases(chess_player_id TEXT,username_key TEXT,first_seen_at TEXT);
    CREATE TABLE p2k_g_identity_map(username_key TEXT,chess_player_id TEXT,trusted INTEGER);");
    $q=$db->prepare("INSERT INTO p2k_g_players VALUES(?,?,?,'basic',1500,1500,datetime('now'))");
    $p=['frequency'=>'weekly','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'member@example.invalid','revision'=>'0'];
    $now=time();
    for($i=1;$i<=14;$i++){
        $id=(string)(100+$i);$name='member'.$id;$q->execute([$id,$name,$i===1?0:1]);
        $s->save('@pid:'.$id,$p,$name);$s->requestVerification('@pid:'.$id,$now);
    }
    must(!$s->verificationWorkerState()['enabled']&&!VerificationWorker::pending(Registry::CLUB),'default paused');
    must($s->verificationPage(1)['total']===14&&count($s->verificationPage(1)['rows'])===10&&count($s->verificationPage(2)['rows'])===4,'ten per page');
    must(VerificationWorker::maintenance($db,Registry::CLUB,microtime(true)+11)['status']==='paused_or_idle','no SMTP by default');
    $s->setVerificationWorker(true,'admin');must(VerificationWorker::pending(Registry::CLUB),'explicit enable and pending');
    must(!VerificationWorker::pending('team-france'),'club isolation');
    must(VerificationWorker::maintenance($db,Registry::CLUB,microtime(true)+1)['status']==='deferred','runtime deadline');
    $statePath=$runtime.'/release-control/state.json';$state=file_get_contents($statePath);
    file_put_contents($statePath,json_encode(['mode'=>'slots','public_release'=>'other']));
    must(!VerificationWorker::pending(Registry::CLUB)&&VerificationWorker::maintenance($db,Registry::CLUB,microtime(true)+11)['status']==='inactive_runtime','candidate denied');
    file_put_contents($statePath,$state);
    $db->exec("UPDATE p2k_g_state SET last_roster_fetch='2000-01-01 00:00:00'");
    must(VerificationWorker::maintenance($db,Registry::CLUB,microtime(true)+11)['status']==='roster_deferred','stale roster denied');
    $db->exec("UPDATE p2k_g_state SET last_roster_fetch=datetime('now')");
    must($s->verificationCounts()['queued']===14,'no send before valid worker');
    echo "PASS worker default pause, private control, pagination, promoted runtime, budget and stale roster\n";exit;
}
$s=Registry::open($root);$green=new PDO('sqlite:'.$root.'/green.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($action==='process_dedicated'){
    require $app.'/server/emailalerts/src/DeliveryLane.php';
    $r=\P2K\EmailAlerts\DeliveryLane::tick($root,static fn()=>$green,microtime(true)+15);
    must($r['channel']==='verification','dedicated verification channel');
    echo json_encode($r);exit;
}
if($action==='process'){
    $r=VerificationWorker::maintenance($green,Registry::CLUB,microtime(true)+11);
    echo json_encode($r);exit;
}
if($action==='assert_accept'){
    must($s->verificationStatus('@pid:101')['state']==='cancelled','known former member skipped');
    must($s->verificationStatus('@pid:102')['state']==='sent','one SMTP acceptance');
    must($s->verificationCounts()['queued']===12,'other requests unchanged');
    must($s->verificationWorkerState()['last_status']==='smtp_accepted','worker result');
    must(!$s->reserveVerificationAttempt(time()),'global five minute gate');
    require $app.'/server/emailalerts/src/DeliveryLane.php';
    $hb=\P2K\EmailAlerts\DeliveryLane::status($root,time());
    must($hb['active']&&$hb['channel']==='verification'&&$hb['result']==='smtp_accepted','dedicated verification heartbeat');
    $result=\P2K\EmailAlerts\DeliveryLane::tick($root,static function(){throw new RuntimeException('No Green connection allowed during cooldown');},microtime(true)+15);
    must($result['status']==='rate_limited'&&$result['channel']==='none','shared automatic cooldown skips Green entirely');
    must(!VerificationWorker::pending(Registry::CLUB),'rate limited');
    // Simulated elapsed clock for isolated fixture only, no production waiting.
    $db=new PDO('sqlite:'.Registry::privateRoot($root).'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('UPDATE pra_verification_worker SET last_attempt=last_attempt-301');
    $s->setVerificationWorker(false,'admin');must(!VerificationWorker::pending(Registry::CLUB),'pause preserves queue');
    $s->setVerificationWorker(true,'admin');must(VerificationWorker::pending(Registry::CLUB),'resume');
    echo "PASS real SMTP accepted one request, membership rejection and global rate limit\n";exit;
}
if($action==='assert_failure'){
    must($s->verificationStatus('@pid:103')['state']==='failed','unconfirmed transport terminal');
    must($s->verificationWorkerState()['last_status']==='transport_not_confirmed','redacted failure');
    must($s->claimVerification('@pid:103',time())===null,'no automatic retry');
    $now=time();$db=new PDO('sqlite:'.Registry::privateRoot($root).'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("UPDATE pra_verification SET requested=".($now-86401)." WHERE record_key='@pid:104'");
    $job=$s->claimVerification('@pid:105',$now);must($job!==null,'fixture abandoned claim');
    $db->exec("UPDATE pra_verification SET updated=".($now-901)." WHERE record_key='@pid:105'");
    $s->verificationSweep($now);
    must($s->verificationStatus('@pid:104')['state']==='failed'&&$s->verificationStatus('@pid:105')['state']==='failed','expired and abandoned requests terminal');
    $safe=json_encode([$s->verificationPage(1),$s->verificationWorkerState(),$s->verificationCounts()]);
    must(!str_contains($safe,'member@example.invalid')&&!str_contains($safe,'token_hash')&&!str_contains($safe,'fixture-password'),'no secret projection');
    must(!Registry::diagnostics($root)['delivery_enabled'],'recruitment remains disabled');
    echo "PASS failed and abandoned attempts never retry, stale queue expires and diagnostics redacted\n";exit;
}
throw new RuntimeException('Unknown fixture action');
