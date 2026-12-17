<?php
declare(strict_types=1);
// Actual protected sender in an isolated active-release runtime; SMTP loopback only.
use P2K\EmailAlerts\{Registry,Planner,SenderStore,SenderWorker};
use P2K\Green\RegistrationRoster;
$root=$argv[1];$action=$argv[2];$runtime=$root.'/runtime';$app=$runtime.'/release-control/runtime-trees/fixture/app';
require $app.'/server/team-points/src/Repository.php';
require $app.'/server/emailalerts/src/SenderWorker.php';
require_once __DIR__.'/fixtures/green_club_membership_fixture.php';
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
    // A real, validated PNG is already cached: the sender must not need
    // external CDN access during the isolated SMTP qualification.
    $img=base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGP8nyfHQApgIkn1qIZRDUNKAwDrxwGr9euF3AAAAABJRU5ErkJggg==',true);
    $cache=Registry::privateRoot($root).'/message-images-v1';mkdir($cache,0700);
    $f=$cache.'/'.hash('sha256','https://images.chesscomfiles.com/uploads/v1/fixture.png').'.img';file_put_contents($f,$img);chmod($f,0600);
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
        CREATE TABLE p2k_g_match_players(match_id INT,username_key TEXT,is_p2k INT,start_rating INT);
        CREATE TABLE p2k_tp_opponent_aliases(club_slug TEXT,alias_slug TEXT,canonical_slug TEXT);
        CREATE TABLE p2k_tp_opponents(club_slug TEXT,opponent_slug TEXT,display_name TEXT,club_url TEXT,country_code TEXT,icon_url TEXT,icon_checked_at TEXT,profile_updated_at TEXT,disabled INT);
        INSERT INTO p2k_tp_opponents VALUES('promote-to-king','fixture-opponent','Fixture opponent','https://www.chess.com/club/fixture-opponent','','https://images.chesscomfiles.com/uploads/v1/fixture.png',datetime('now'),datetime('now'),0);");
    foreach(range(900,903) as $mid){
        $q=$g->prepare("INSERT INTO p2k_g_matches VALUES(?,?,?,?,?,strftime('%s','now')+3600,'chess','86400',1800,'capped',datetime('now'),2,0,2,2,0,1,'promote-to-king',0,'daily','daily','registered','registered',NULL)");
        $q->execute([$mid,'https://www.chess.com/club/matches/'.$mid,'TCMAC full league '.$mid,'Fixture opponent','https://www.chess.com/club/fixture-opponent']);
        $q=$g->prepare('INSERT INTO p2k_g_match_players VALUES(?,?,?,?)');
        foreach([['p1',1,1300],['p2',1,1400],['q1',0,1500],['q2',0,1600]] as [$name,$ours,$rating])$q->execute([$mid,$name,$ours,$rating]);
        $q=$g->prepare('SELECT username_key,is_p2k,start_rating FROM p2k_g_match_players WHERE match_id=?');$q->execute([$mid]);
        $g->prepare('UPDATE p2k_g_matches SET registration_roster_hash=? WHERE match_id=?')->execute([RegistrationRoster::signature($q->fetchAll(PDO::FETCH_ASSOC)),$mid]);
    }
    $now=time();fixtureClubSeed($g,$now-30);$zone='UTC';
    foreach(['UTC','Pacific/Kiritimati','Pacific/Honolulu'] as $z)if((int)(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($z))->format('G')>=8){$zone=$z;break;}
    $p=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>$zone,'consent'=>'1','email'=>'member@example.invalid','revision'=>'0'];
    foreach([['97178750','ximoon'],['102','other']] as [$id,$name]){
        $key='@pid:'.$id;$s->save($key,array_replace($p,['email'=>$id==='102'?'other@example.invalid':'member@example.invalid']),$name);$s->requestVerification($key,$now-1000);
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
    // A changed opposing club membership must be honored before transport.
    $g->exec("INSERT INTO p2k_g_player_clubs VALUES('97178750','fixture-opponent')");
    mustS(SenderWorker::revalidate($s,$g,$j,$now,microtime(true)+5)===[],'newly joined opponent removed from live plan');
    $g->exec("DELETE FROM p2k_g_player_clubs WHERE chess_player_id='97178750' AND club_slug='fixture-opponent'");
    $g->prepare("UPDATE p2k_g_player_club_snapshots SET checked_at=? WHERE chess_player_id='97178750'")->execute([$now-259201]);
    $clubDeferred=false;
    mustS(SenderWorker::revalidate($s,$g,$j,$now,microtime(true)+5,$clubDeferred)===null&&$clubDeferred,'stale clubs defer before SMTP rather than authorize');
    mustS(SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+11,false,static fn()=>['deferred'=>true,'reason'=>'Gateway deferred request'])['status']==='club_membership_deferred','actual sender defers before claim');
    mustS($d->next($now+1,0)===null&&$d->counts($now+1,null,'critical')['queued']===1,'pre-claim wait retains queued intent');
    mustS(!$d->claim((int)$j['plan_id'],$j['matches'],$now+1,0),'deferred job cannot be claimed early');
    mustS($s->capacity($root)->status($now+1,24)['recruitment']===0,'no SMTP reservation on unknown club data');
    $acquisition='';$calls=0;
    $live=SenderWorker::revalidate($s,$g,$j,$now,microtime(true)+15,$clubDeferred,static function($url,$deadline)use(&$calls,$now){
        $calls++;mustS(str_ends_with($url,'/player/ximoon/clubs'),'sender uses exact current player');
        return ['status'=>200,'json'=>['clubs'=>[['@id'=>'https://api.chess.com/pub/club/promote-to-king']]],'observed_epoch'=>$now];
    },$acquisition);
    mustS($calls===1&&count($live??[])===2&&!$clubDeferred&&str_contains($acquisition,'refreshed in Green'),'shared pre-claim acquisition restores eligibility');
    mustS($s->capacity($root)->status($now+1,24)['recruitment']===0,'preparation alone never reserves SMTP');
    // Simulate the five-minute pre-claim retry deadline without sleeping.
    privateDb($root)->prepare("UPDATE pra_sender_jobs SET updated=? WHERE plan_id=?")->execute([$now-301,$j['plan_id']]);
    fixtureClubSeed($g,$now);
    mustS($d->next($now,0)!==null,'refreshed snapshot can be reconsidered');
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
if($action==='process_dedicated'){
    require $app.'/server/emailalerts/src/DeliveryLane.php';
    $r=\P2K\EmailAlerts\DeliveryLane::tick($root,static fn()=>$g,microtime(true)+15);
    mustS($r['channel']==='recruitment','dedicated recruitment channel');
    echo json_encode($r);exit;
}
if($action==='process'){echo json_encode(SenderWorker::maintenance($g,Registry::CLUB,microtime(true)+11));exit;}
if($action==='assert_accept'){
    mustS($d->runState($data['first'])['state']==='accepted','real SMTP acceptance receipt');
    mustS(!SenderWorker::pending(Registry::CLUB),'global attempt cooldown');
    mustS(!$d->removeRecent(SenderStore::PILOT,[['matchId'=>'900']],$now),'attempted match suppressed');
    $planner=new Planner($s,$g);$l=$planner->ledger();
    $duplicate=$planner->start('critical',['900'],'duplicate-only','admin',$now);
    $r=$planner->step($duplicate,$now,microtime(true)+5);
    $counts=$d->criticalPreviewCounts($duplicate,$now);
    mustS($counts===['eligible'=>1,'sendable'=>0,'duplicate_only'=>1,'suppressed'=>1]&&!$d->canAuthorize($r,$now),'duplicate-only preview cannot authorize live delivery');
    $l->cancel($duplicate,'admin',$now);
    $run=campaign($s,$g,['900','902'],$now,true);
    $counts=$d->criticalPreviewCounts($run,$now);
    mustS($counts===['eligible'=>1,'sendable'=>1,'duplicate_only'=>0,'suppressed'=>1]&&$d->recentAttempts(SenderStore::PILOT,$now)[900]['state']==='accepted','mixed recent attempt visible and fresh match still sendable');
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $j=currentJob($s,$now);
    mustS((int)$j['run_id']===$run&&array_column($d->removeRecent(SenderStore::PILOT,$j['matches'],$now),'matchId')===['902'],'duplicate across live critical plans removed');
    $data['second']=$run;file_put_contents($root.'/fixture.json',json_encode($data));
    echo "PASS real critical SMTP acceptance, one attempt per five minutes, match deduplication across live plans\n";exit;
}
if($action==='assert_failure'){
    mustS($d->runState($data['second'])['state']==='not_confirmed','lost final SMTP response terminal');
    mustS(!$d->removeRecent(SenderStore::PILOT,[['matchId'=>'902']],$now),'ambiguous match suppressed');
    mustS($d->recentAttempts(SenderStore::PILOT,$now)[902]['state']==='not_confirmed','unconfirmed attempts visible in duplicate review');
    echo "PASS F refinement duplicate-only authorization blocked, mixed preview counts and ambiguous attempts preserved\n";
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $d->refresh($now);mustS($d->next($now)===null,'no automatic retry');
    // Enable only future digest slots; a test-only old consent time permits a real
    // Planner local-time due slot. Existing production enrollment logic unchanged.
    $db=privateDb($root);$db->exec("UPDATE subscriptions SET consented_at='2020-01-01T00:00:00Z'");
    $slot=Planner::slot($s->own(SenderStore::PILOT),$now);mustS($slot!==null,'real local digest slot');
    $g->exec('UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id IN (901,902)');
    // Match 900 was actually accepted in a critical call. Leave it eligible
    // in the scheduled digest alongside 903, rather than suppressing it.
    $p=new Planner($s,$g);$l=$p->ledger();
    $d->setChannel('critical',false,'admin',$now);
    $d->setChannel('digest',true,'admin',$slot['due']-1);
    $l->setAutomatic(true,'admin',$now);
    $res=$p->scheduled($now,microtime(true)+5);
    mustS($res['status']==='completed','real automatic due planning');
    $j=currentJob($s,$now);
    mustS($j['kind']==='digest'&&array_column($j['matches'],'matchId')===['900','903'],'scheduled pilot digest, other recipient not admitted');
    $data['digest']=(int)$j['run_id'];$data['critical_attempt']=$d->recentAttempts(SenderStore::PILOT,$now)[900]['attempted'];file_put_contents($root.'/fixture.json',json_encode($data));
    echo "PASS ambiguous transport never retries; independent live digest uses actual local schedule and qualifying plan\n";exit;
}
if($action==='assert_digest'){
    mustS($d->runState($data['digest'])['state']==='accepted','real scheduled digest accepted');
    $perf=$s->performance()->summary(time(),7)['stats'];
    foreach(['generation_ms','smtp_ms','queue_ms','latency_ms','digest_accepted','planning_run_ms'] as $metric)mustS(($perf[$metric]['n']??0)>0,'real recorded stage '.$metric);
    require $app.'/server/emailalerts/src/DeliveryLane.php';
    $lane=\P2K\EmailAlerts\DeliveryLane::status($root,$now);
    mustS($lane['active']&&$lane['channel']==='recruitment'&&$lane['result']==='smtp_accepted','dedicated heartbeat reflects real digest');
    mustS(\P2K\EmailAlerts\DeliveryLane::acquire($root,false,$now)===null,'healthy dedicated heartbeat excludes maintenance');
    $recent=$d->recentAttempts(SenderStore::PILOT,$now);
    mustS($recent[900]['attempted']===$data['critical_attempt']&&!isset($recent[903]),'digest does not overwrite prior critical reservation or suppress a new critical call');
    mustS(count($d->removeRecent(SenderStore::PILOT,[['matchId'=>'900'],['matchId'=>'903']],$now,'digest'))===2,'next digest can retain all relevant matches');
    mustS(array_column($d->removeRecent(SenderStore::PILOT,[['matchId'=>'900'],['matchId'=>'903']],$now),'matchId')===['903'],'critical-only 24 hour protection');
    mustS($s->capacity($root)->status($now,24)['recruitment']===3,'accepted and ambiguous SMTP reservations count across all recruitment messages');
    $d->setChannel('all',false,'admin',$now);mustS(!SenderWorker::pending(Registry::CLUB),'emergency stop');
    $safe=json_encode($d->page(1));mustS(!str_contains($safe,'@example.invalid')&&!str_contains($safe,'token_hash')&&!str_contains($safe,'fingerprint'),'safe history');
    mustS($s->delivery()->counts($now)['held']===2,'old held entries unchanged');
    echo "PASS real scheduled digest SMTP acceptance, emergency stop and redacted history\n";exit;
}
if($action==='seed_production'){
    // Preserve the actual accepted E2 history and never broaden earlier intent.
    $g->exec('UPDATE p2k_g_matches SET registration_locked=0 WHERE match_id=901');
    $d->setMode('critical','pilot',$d->resolvePilots('other'),'admin',$now-3);
    mustS($d->recipientAllowed('critical','@pid:102')&&!$d->recipientAllowed('critical',SenderStore::PILOT),'selected pilot is stable other, not hardcoded ximoon');
    $pilot=campaign($s,$g,['901'],$now-2,true);$d->refresh($now-2);
    mustS($d->counts($now-2,$pilot)['queued']===1&&$d->audienceCount($pilot)===1,'pilot admits exactly selected other account');
    $d->setMode('critical','production',[],'admin',$now-1);
    $d->refresh($now);
    mustS($d->counts($now,$pilot)['cancelled']===1&&$d->awaiting($now,$pilot)===0,'scope change revokes old pilot intent rather than broadening');
    mustS($d->controls()['digest']['mode']==='paused','independent digest mode');
    mustS((int)privateDb($root)->query("SELECT enabled FROM pra_sender_controls WHERE kind='critical'")->fetchColumn()===0,'old E2 sender cannot accidentally transmit broader scope on rollback');
    $g->exec("INSERT INTO p2k_g_players VALUES('103','pending',1,'basic',1750,1750,datetime('now')); INSERT INTO p2k_g_player_aliases VALUES('103','pending','2020-01-01 00:00:00')");
    fixtureClubSeed($g,$now);
    $s->save('@pid:103',['frequency'=>'critical','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>'pending@example.invalid','revision'=>'0'],'pending');
    $prod=campaign($s,$g,['901'],$now,true);
    $d->refresh($now);
    mustS($d->audienceCount($prod)===2&&$d->counts($now,$prod)['queued']===2&&!$d->recipientAllowed('critical','@pid:103'),'production admits both and only verified configured recipients');
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $j=$d->next($now);mustS($j&&$j['record_key']==='@pid:102'&&(int)$j['run_id']===$prod,'first production recipient');
    $data['production']=$prod;file_put_contents($root.'/fixture.json',json_encode($data));
    echo "PASS F selected pilot allowlist, revoked old intent, independent production activation and verified-only multi-recipient admission\n";exit;
}
if($action==='assert_production_first'){
    mustS($d->counts($now,$data['production'])['accepted']===1&&$d->counts($now,$data['production'])['queued']===1,'first distinct production receipt');
    mustS(!$d->next($now),'global cadence applies across recipients');
    privateDb($root)->exec('UPDATE pra_sender_clock SET last_attempt=last_attempt-301');
    $j=$d->next($now);mustS($j&&$j['record_key']===SenderStore::PILOT,'next different production recipient');
    echo "PASS F production per-recipient receipts and shared global rate cap\n";exit;
}
if($action==='assert_production_second'){
    mustS($d->counts($now,$data['production'])['accepted']===2,'two distinct real SMTP acceptances in one production campaign');
    mustS($d->counts($now,$data['first'])['accepted']===1&&$s->delivery()->counts($now)['held']===2,'E2 history and held isolation preserved');
    $d->setMode('all','paused',[],'admin',$now);
    mustS(!$d->recipientAllowed('critical','@pid:102')&&!$d->recipientAllowed('digest',SenderStore::PILOT),'emergency stop across production and pilot');
    $safe=json_encode([$d->page(1),$d->workerStatus(),$d->counts($now)]);
    mustS(!str_contains($safe,'@example.invalid')&&!str_contains($safe,'token_hash')&&!str_contains($safe,'fingerprint'),'safe production monitor and history');
    // Simulate upgrade of exact E2 schema/control row without exposing addresses.
    $d->setChannel('critical',true,'admin',$now);
    $db=privateDb($root);$db->exec('DROP TABLE pra_sender_modes; DROP TABLE pra_sender_pilots; DROP TABLE pra_sender_monitor; ALTER TABLE pra_sender_intents DROP COLUMN audience_count');
    $migrated=Registry::open($root)->sender();
    mustS($migrated->controls()['critical']['mode']==='pilot'&&$migrated->recipientAllowed('critical',SenderStore::PILOT)&&!$migrated->recipientAllowed('critical','@pid:102')&&$migrated->counts($now,$data['production'])['accepted']===2,'E2 additive upgrade retains singleton pilot and accepted history');
    $migrated->setMode('all','paused',[],'admin',$now);
    echo "PASS F two real production SMTP messages to distinct recipients, no pending recipient, rollback-safe singleton migration and emergency stop\n";exit;
}
if($action==='seed_g3_batch'){
    $d->setMode('critical','production',[],'admin',$now-2);
    $prod=campaign($s,$g,['903'],$now,true);
    $cfg=\P2K\EmailAlerts\VerificationTransport::config($root);
    $s->capacity($root)->configure($cfg,'2020-01-01',400,$now,'admin');
    sodium_memzero($cfg['password']);
    privateDb($root)->exec('UPDATE pra_smtp_attempts SET attempted='.($now-120));
    $data['g3']=$prod;file_put_contents($root.'/fixture.json',json_encode($data));exit;
}
if($action==='process_g3_batch'){
    require_once $app.'/server/emailalerts/src/DeliveryLane.php';
    $r=\P2K\EmailAlerts\DeliveryLane::tick($root,static fn()=>$g,microtime(true)+20);
    mustS($r['accepted']===2&&$r['status']==='smtp_accepted','two sequential SMTP acceptances in one G3 tick: '.json_encode($r));
    echo json_encode($r);exit;
}
if($action==='assert_g3_batch'){
    mustS($d->counts($now,$data['g3'])['accepted']===2,'G3 independent recipient receipts');
    $p=$s->capacity($root)->performance($now,400);
    mustS($p['total']===7,'all seven SMTP reservations counted');
    $d->setMode('all','paused',[],'admin',$now);
    $cfg=\P2K\EmailAlerts\VerificationTransport::config($root);
    $capacity=$s->capacity($root);
    $capacity->configure($cfg,'2020-01-01',1,$now,'admin');
    mustS(!$capacity->available($now,1,true),'fixture really has no capacity');
    require_once $app.'/server/emailalerts/src/DeliveryLane.php';
    $idle=\P2K\EmailAlerts\DeliveryLane::tick($root,static function(){throw new RuntimeException('Idle must not connect Green');},microtime(true)+15);
    mustS($idle['status']==='idle'&&$idle['channel']==='none','no eligible work is idle under fast policy even when reservations are exhausted');
    $capacity->configure($cfg,'2020-01-01',400,$now,'admin');sodium_memzero($cfg['password']);
    echo "PASS G3 two real sequential TLS deliveries in one bounded tick; G3.6 idle diagnostic without Green or SMTP\n";exit;
}
if($action==='g3_scale'){
    $now=strtotime('next Monday 08:05:00 UTC');$stamp=gmdate('Y-m-d H:i:s',$now);
    $g->exec("UPDATE p2k_g_state SET last_roster_fetch='$stamp';UPDATE p2k_g_players SET stats_checked_at='$stamp';UPDATE p2k_g_matches SET start_epoch=".($now+8*3600).",last_verified_at='$stamp'");
    $player=$g->prepare("INSERT INTO p2k_g_players VALUES(?,?,1,'basic',?,?,?)");
    $alias=$g->prepare("INSERT INTO p2k_g_player_aliases VALUES(?,?,'2020-01-01 00:00:00')");
    for($i=0;$i<1197;$i++){
        $id=(string)(2000+$i);$key='@pid:'.$id;$name='scale'.$id;$rating=$i%5===0?2000:1750;
        $player->execute([$id,$name,$rating,$rating,$stamp]);$alias->execute([$id,$name]);
        $s->save($key,['frequency'=>$i%2?'weekly':'daily','critical'=>'1','category'=>'all','variants'=>['standard'],'all_times'=>true,'timezone'=>'UTC','consent'=>'1','email'=>$name.'@example.invalid','revision'=>'0'],$name);
        if($i%10!==0){$s->requestVerification($key,$now-60);$j=$s->claimVerification($key,$now-59);$s->finishVerification($key,$j['attempt'],true,$now-58);$s->confirmVerification($key,$j['token'],$now-57);}
    }
    fixtureClubSeed($g,$now);
    // Mix custom local schedules into the existing 1200-member regression, retaining all original gates.
    $private=privateDb($root);
    $private->exec("UPDATE subscriptions SET preferences=json_set(preferences,'$.frequency','custom','$.digest_days',json('[1,3,5]'),'$.digest_hour',8) WHERE CAST(player_id AS INTEGER) BETWEEN 2000 AND 3196 AND CAST(player_id AS INTEGER)%3=0");
    $private->exec("UPDATE subscriptions SET consented_at='2020-01-01T00:00:00Z'");
    $d->setMode('critical','production',[],'admin',$now-1000);
    $d->setMode('digest','production',[],'admin',$now-1000);
    $p=new Planner($s,$g);$l=$p->ledger();
    $scan=$p->dueScan($now,microtime(true)+10);
    mustS($scan['complete']&&$scan['scanned']===1200,'complete bounded 1200-member scan: '.json_encode($scan));
    $run=$p->start('critical',['903'],'Scale fixture','admin',$now);
    for($i=0;$i<60;$i++){ $r=$p->step($run,$now,microtime(true)+5);if($r['status']==='previewed')break; }
    $counts=$l->counts($run);
    mustS($r['status']==='previewed'&&($counts['candidate']??0)>900&&($counts['candidate']??0)<1081,'1200-member eligibility is filtered: '.json_encode($counts));
    $l->approve($run,'admin',$now);$d->authorize($run,(int)$d->controls()['critical']['epoch'],'admin',$now);
    mustS($d->authorizationExpiry($run)===$now+21600,'six-hour immutable intent');
    for($i=0;$i<60;$i++){ $r=$p->step($run,$now,microtime(true)+5);if($r['status']==='authorized')break; }
    mustS($r['status']==='authorized','bounded critical planning completes');
    $l->setAutomatic(true,'admin',$now);
    for($i=0;$i<60;$i++){ $r=$p->scheduled($now,microtime(true)+5);if($r['status']==='completed')break; }
    mustS($r['status']==='completed','bounded simultaneous daily/weekly digest planning completes: '.json_encode($r));
    for($i=0;$i<60;$i++)$d->refresh($now);
    $cc=$d->counts($now,null,'critical');$dc=$d->counts($now,null,'digest');
    mustS($cc['queued']>900&&$dc['queued']>800,'large distinct campaign and digest queues: '.json_encode([$cc,$dc]));
    $j=$d->next($now+3601,0);mustS($j&&$j['kind']==='critical','critical priority after former one-hour cutoff');
    $d->setMode('all','paused',[],'admin',$now+3602);
    mustS($d->next($now+3602,0)===null,'public emergency stop prevents further admissions');
    echo "PASS G3 1200 real synthetic registry members, mixed eligibility and daily/weekly planning, bounded queues, six-hour intent and production stop\n";exit;
}
throw new RuntimeException('Unknown sender fixture action');
