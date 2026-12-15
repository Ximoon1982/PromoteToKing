<?php
declare(strict_types=1);
// Actual protected sender in an isolated active-release runtime; SMTP loopback only.
use P2K\EmailAlerts\{Registry,Planner,SenderStore,SenderWorker};
use P2K\Green\RegistrationRoster;
$root=$argv[1];$action=$argv[2];$runtime=$root.'/runtime';$app=$runtime.'/release-control/runtime-trees/fixture/app';
require $app.'/server/emailalerts/src/SenderWorker.php';
putenv('P2K_TP_CONFIG='.$root.'/server/team-points/config/config.local.php');
function mustS(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL sender '.$why);}
function denyS(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException|RuntimeException){return;}throw new RuntimeException('FAIL sender '.$why);}
function privateDb(string $root):PDO{return new PDO('sqlite:'.Registry::privateRoot($root).'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
function campaign(Registry $s,PDO $g,array $ids,int $now,bool $live):int
{
    $p=new Planner($s,$g);$l=$p->ledger();$sender=$s->sender();
    $run=$p->start('critical',$ids,'Fixture administrator note','admin',$now);
    $r=$p->step($run,$now,microtime(true)+5);
    mustS($r['status']==='previewed'&&($l->counts($run)['candidate']??0)===2,'two actual eligible subscribers in preview');
    if($live)mustS($sender->canAuthorize($r,$now),'current eligible pilot preview');
    $l->approve($run,'admin',$now);
    if($live)$sender->authorize($run,(int)$sender->controls()['critical']['epoch'],'admin',$now);
    $r=$p->step($run,$now,microtime(true)+5);mustS($r['status']==='authorized','bounded actual approval');
    return $run;
}
function currentJob(Registry $s,int $now):array
{
    $d=$s->sender();$d->refresh($now);$j=$d->next($now);
    mustS($j!==null&&$j['record_key']===SenderStore::PILOT,'only explicit pilot admitted');return $j;
}
if($action==='seed'){
    $s=Registry::initialize($root);$s->setEnrollment(true,'admin');
    $dir=Registry::privateRoot($root).'/transport';mkdir($dir,0700);
    $cfg=['host'=>'smtp.pra.test','port'=>465,'security'=>'tls','username'=>'fixture-user','password'=>'fixture-password','from'=>'sender@example.invalid','verification_enabled'=>false];
    file_put_contents($dir.'/smtp.json',json_encode($cfg));chmod($dir.'/smtp.json',0600);
    $g=new PDO('sqlite:'.$root.'/green.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $g->exec("CREATE TABLE p2k_g_state(club_slug TEXT,last_roster_fetch TEXT);
        INSERT INTO p2k_g_state VALUES('promote-to-king',datetime('now'));
        CREATE TABLE p2k_g_players(chess_player_id TEXT,username_key TEXT,current_member INT,account_status TEXT,daily_rating INT,chess960_rating INT,stats_checked_at TEXT);
        INSERT INTO p2k_g_players VALUES('97178750','ximoon',1,'basic',1750,1750,datetime('now')),('102','other',1,'basic',1750,1750,datetime('now'));
        CREATE TABLE p2k_g_player_aliases(chess_player_id TEXT,username_key TEXT,first_seen_at TEXT);
        INSERT INTO p2k_g_player_aliases SELECT chess_player_id,username_key,'2020-01-01 00:00:00' FROM p2k_g_players;
        CREATE TABLE p2k_g_identity_map(username_key TEXT,chess_player_id TEXT,trusted INT);
        CREATE TABLE p2k_g_matches(match_id INT,web_url TEXT,name TEXT,opponent_name TEXT,opponent_url TEXT,start_epoch INT,rules TEXT,time_control TEXT,max_rating INT,max_rating_state TEXT,last_verified_at TEXT,board_count INT,min_rating INT,min_team_players INT,max_team_players INT,registration_locked INT,club_verified INT,verified_club_slug TEXT,is_void INT,time_class TEXT,index_time_class TEXT,status TEXT,index_bucket TEXT,registration_roster_hash TEXT);
        CREATE TABLE p2k_g_match_players(match_id INT,username_key TEXT,is_p2k INT,start_rating INT);");
    foreach(range(900,903) as $mid){
        $q=$g->prepare("INSERT INTO p2k_g_matches VALUES(?,?,?,?,?,strftime('%s','now')+3600,'chess','86400',1800,'capped',datetime('now'),2,0,2,2,0,1,'promote-to-king',0,'daily','daily','registered','registered',NULL)");
        $q->execute([$mid,'https://www.chess.com/club/matches/'.$mid,'TCMAC full league '.$mid,'Fixture opponent','']);
        $q=$g->prepare('INSERT INTO p2k_g_match_players VALUES(?,?,?,?)');
        foreach([['p1',1,1300],['p2',1,1400],['q1',0,1500],['q2',0,1600]] as [$name,$ours,$rating])$q->execute([$mid,$name,$ours,$rating]);
        $q=$g->prepare('SELECT username_key,is_p2k,start_rating FROM p2k_g_match_players WHERE match_id=?');$q->execute([$mid]);
        $g->prepare('UPDATE p2k_g_matches SET registration_roster_hash=? WHERE match_id=?')->execute([RegistrationRoster::signature($q->fetchAll(PDO::FETCH_ASSOC)),$mid]);
    }
    $now=time();$zone='UTC';
    foreach(['UTC','Pacific/Kiritimati','Pacific/Honolulu'] as $z)if((int)(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($z))->format('G')>=8){$zone=$z;break;}
    $p=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>$zone,'consent'=>'1','email'=>'member@example.invalid','revision'=>'0'];
    foreach([['97178750','ximoon'],['102','other']] as [$id,$name]){
        $key='@pid:'.$id;$s->save($key,$p,$name);$s->requestVerification($key,$now-1000);
        $v=$s->claimVerification($key,$now-999);$s->finishVerification($key,$v['attempt'],true,$now-998);$s->confirmVerification($key,$v['token'],$now-997);
    }
    $d=$s->sender();mustS(!$d->controls()['critical']['enabled']&&!$d->controls()['digest']['enabled']&&$d->pilotReady(),'default off, verified pilot');
    $old=campaign($s,$g,['900'],$now-20,false);
    mustS($s->delivery()->stageRun($old,'admin',$now-19)===2,'old held entries for two users');
    mustS(!SenderWorker::pending(Registry::CLUB),'held does not send');
    $d->setChannel('critical',true,'admin',$now-10);
    mustS(!$d->canAuthorize($s->planning()->run($old),$now),'old run cannot be released');
    $d->refresh($now);mustS($d->page(1)['total']===0,'no old held jobs after enable');
    $run=campaign($s,$g,['900','901'],$now,true);
    $j=currentJob($s,$now);mustS((int)$j['run_id']===$run&&count($j['matches'])===2,'live plan not suppressed by abandoned held planning');
    denyS(fn()=>$s->delivery()->stageRun($run,'admin',$now),'live run cannot be manually held');
    denyS(fn()=>$s->recruitmentAddress((int)$j['plan_id'],SenderStore::PILOT,(int)$j['revision'],$now),'address inaccessible before claim');
    mustS($d->page(1)['total']===1&&$s->delivery()->counts($now)['held']===2,'held and live ledgers independent');
    $g->exec('UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id=901');
    $actual=SenderWorker::revalidate($s,$g,$j,$now,microtime(true)+5);
    mustS(array_column($actual,'matchId')===['900'],'current lock removes match from approved audience');
    denyS(fn()=>(new Planner($s,$g))->start('critical',['901'],'','admin',$now),'locked selection rejected server-side');
    $g->exec("UPDATE p2k_g_state SET last_roster_fetch='2000-01-01 00:00:00'");
    mustS(SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+11)['status']==='freshness_deferred','stale membership defers');
    $g->exec("UPDATE p2k_g_state SET last_roster_fetch=datetime('now')");
    $statePath=$runtime.'/release-control/state.json';$state=file_get_contents($statePath);
    file_put_contents($statePath,json_encode(['mode'=>'slots','public_release'=>'other']));
    mustS(!SenderWorker::pending(Registry::CLUB)&&SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+11)['status']==='inactive_runtime','nonpromoted runtime rejected');
    file_put_contents($statePath,$state);
    mustS(!SenderWorker::pending('team-france')&&SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+1)['status']==='deferred','club isolation and budget');
    mustS(SenderWorker::pending(Registry::CLUB),'current live job pending');
    file_put_contents($root.'/fixture.json',json_encode(['first'=>$run,'old'=>$old]));
    echo "PASS sender default pause, legacy held isolation, real audience approval, pilot only, locked/stale revalidation, promoted runtime and budget\n";exit;
}
$s=Registry::open($root);$g=new PDO('sqlite:'.$root.'/green.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$d=$s->sender();$data=json_decode(file_get_contents($root.'/fixture.json'),true);$now=time();
if($action==='process'){echo json_encode(SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+11));exit;}
if($action==='assert_accept'){
    mustS($d->runState($data['first'])['state']==='accepted','real SMTP acceptance receipt');
    mustS(!SenderWorker::pending(Registry::CLUB),'global attempt cooldown');
    mustS(!$d->removeRecent(SenderStore::PILOT,[['matchId'=>'900']],$now),'attempted match suppressed');
    $run=campaign($s,$g,['900','902'],$now,true);
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $j=currentJob($s,$now);
    mustS((int)$j['run_id']===$run&&array_column($d->removeRecent(SenderStore::PILOT,$j['matches'],$now),'matchId')===['902'],'duplicate across live critical plans removed');
    $data['second']=$run;file_put_contents($root.'/fixture.json',json_encode($data));
    echo "PASS real critical SMTP acceptance, one attempt per five minutes, match deduplication across live plans\n";exit;
}
if($action==='assert_failure'){
    mustS($d->runState($data['second'])['state']==='not_confirmed','lost final SMTP response terminal');
    mustS(!$d->removeRecent(SenderStore::PILOT,[['matchId'=>'902']],$now),'ambiguous match suppressed');
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $d->refresh($now);mustS($d->next($now)===null,'no automatic retry');
    // Enable only future digest slots; a test-only old consent time permits a real
    // Planner local-time due slot. Existing production enrollment logic unchanged.
    $db=privateDb($root);$db->exec("UPDATE subscriptions SET consented_at='2020-01-01T00:00:00Z'");
    $slot=Planner::slot($s->own(SenderStore::PILOT),$now);mustS($slot!==null,'real local digest slot');
    $g->exec('UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id IN (900,901,902)');
    $p=new Planner($s,$g);$l=$p->ledger();
    $d->setChannel('critical',false,'admin',$now);
    $d->setChannel('digest',true,'admin',$slot['due']-1);
    $l->setAutomatic(true,'admin',$now);
    $res=$p->scheduled($now,microtime(true)+5);
    mustS($res['status']==='completed','real automatic due planning');
    $j=currentJob($s,$now);
    mustS($j['kind']==='digest'&&array_column($j['matches'],'matchId')===['903'],'scheduled pilot digest, other recipient not admitted');
    $data['digest']=(int)$j['run_id'];file_put_contents($root.'/fixture.json',json_encode($data));
    echo "PASS ambiguous transport never retries; independent live digest uses actual local schedule and qualifying plan\n";exit;
}
if($action==='assert_digest'){
    mustS($d->runState($data['digest'])['state']==='accepted','real scheduled digest accepted');
    $d->setChannel('all',false,'admin',$now);mustS(!SenderWorker::pending(Registry::CLUB),'emergency stop');
    $safe=json_encode($d->page(1));mustS(!str_contains($safe,'@example.invalid')&&!str_contains($safe,'token_hash')&&!str_contains($safe,'fingerprint'),'safe history');
    mustS($s->delivery()->counts($now)['held']===2,'old held entries unchanged');
    echo "PASS real scheduled digest SMTP acceptance, emergency stop and redacted history\n";exit;
}
throw new RuntimeException('Unknown sender fixture action');
