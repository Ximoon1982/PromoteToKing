<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Planner,MessageRenderer};
require __DIR__.'/pra_b3_v21611.php';
require dirname(__DIR__).'/server/emailalerts/src/Planner.php';
require dirname(__DIR__).'/server/emailalerts/src/MessageRenderer.php';
function must31(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('FAIL G3.1 '.$m);}
function deny31(callable $fn):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('Invalid input accepted');}
function clean31(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)clean31($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-g31-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
    $now=strtotime('2026-12-14 08:15:00 UTC');$stamp=gmdate('Y-m-d H:i:s',$now);
    $db->prepare('UPDATE p2k_g_players SET stats_checked_at=?')->execute([$stamp]);
    $db->prepare('UPDATE p2k_g_state SET last_roster_fetch=?')->execute([$stamp]);
    $db->prepare('UPDATE p2k_g_matches SET last_verified_at=?')->execute([$stamp]);
    $db->prepare("INSERT INTO p2k_g_players VALUES(?,?,?,1,'basic',0,0,?)")->execute(['124','unrated','unrated',$stamp]);
    $db->prepare("INSERT INTO p2k_g_player_aliases VALUES(?,?,'2020-01-01 00:00:00')")->execute(['124','unrated']);
    fixtureClubSeed($db,$now);
    $s=Registry::initialize($tmp.'/web');$s->setEnrollment(true,'admin');
    $prefs=['frequency'=>'custom','digest_days'=>['1','3','5'],'digest_hour'=>'9','category'=>'all','critical'=>'1','variants'=>['standard','chess960'],'all_times'=>true,'timezone'=>'Europe/Paris','consent'=>'1','email'=>'sample@example.invalid','revision'=>'0'];
    foreach([['digest_days'=>[]],['digest_days'=>['8']],['digest_hour'=>'24'],['digest_hour'=>'9.5']] as $invalid)deny31(fn()=>Registry::preferences(array_replace($prefs,$invalid)));
    $s->save('@pid:123',$prefs,'alpha');$s->save('@pid:124',$prefs,'unrated');
    $private=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $private->exec("UPDATE subscriptions SET status='active',consented_at='2026-12-01T00:00:00Z'");
    $alpha=$s->own('@pid:123');$slot=Planner::slot($alpha,$now);
    must31($slot['key']==='custom:2026-12-14'&&$slot['due']===strtotime('2026-12-14 08:00 UTC'),'custom Monday 09 CET');
    must31(Planner::nextDue($alpha,$now)===strtotime('2026-12-16 08:00 UTC'),'next selected weekday');
    must31(Planner::slot($alpha,strtotime('2026-12-15 12:00 UTC'))===null,'unselected weekday no catch-up');
    $dst=$alpha;$dst['consented_at']='2026-01-01T00:00:00Z';$dst['preferences']['digest_days']=[7];$dst['preferences']['digest_hour']=2;
    $spring=Planner::nextDue($dst,strtotime('2026-03-28 18:00 UTC'));must31($spring===strtotime('2026-03-29 01:00 UTC'),'nonexistent hour normalized safely');
    $a=Planner::slot($dst,strtotime('2026-10-25 01:30 UTC'));$b=Planner::slot($dst,strtotime('2026-10-25 02:30 UTC'));
    must31($a&&$b&&$a['key']===$b['key'],'repeated DST hour single local-date key');
    $planner=new Planner($s,$db);$l=$planner->ledger();$sender=$s->sender();
    $sender->setMode('digest','production',[],'admin',$now-86400);
    $id=$planner->start('digest',[],'','scheduler',$now);
    $run=$planner->step($id,$now,microtime(true)+10);
    must31($run['status']==='completed'&&($l->counts($id)['planned']??0)===1,'custom digest planned for rated member');
    must31($l->hasDigestSlot('@pid:123','daily:2026-12-14')&&$l->hasDigestSlot('@pid:123','weekly:2026-12-14'),'cross-preset date suppression');
    $assess=$l->digestAssessments(['@pid:124'])['@pid:124']??null;
    must31($assess&&$assess['outcome']==='deferred'&&str_contains($assess['reason'],'rating unavailable')&&(int)$assess['next_check']===$now+3600,'explicit missing-rating deferral');
    must31($planner->dueScan($now+1,microtime(true)+5)['due']===0,'unchanged deferral excluded from actionable scan');
    $db->exec("UPDATE p2k_g_players SET daily_rating=1748,chess960_rating=1757 WHERE chess_player_id='124'");
    $planner=new Planner($s,$db);must31($planner->dueScan($now+1,microtime(true)+5)['due']===1,'changed local rating wakes earlier than fallback');
    $sender->refresh($now);must31($sender->counts($now,null,'digest')['queued']===1,'custom digest enters real sender');
    $before=$s->own('@pid:123');$s->setNotificationsPaused('@pid:123',true,$before['revision'],$now+10);
    $paused=$s->own('@pid:123');
    must31($paused['status']==='paused'&&$paused['email_set']&&$paused['preferences']===$before['preferences']&&$paused['consented_at']===$before['consented_at'],'pause preserves address preferences consent');
    must31(!$sender->recipientAllowed('digest','@pid:123')&&$sender->next($now+10,0)===null&&$sender->counts($now+10,null,'digest')['cancelled']===1,'paused immediately cancels queued live job');
    must31(Planner::slot($paused,$now+10)===null&&Planner::nextDue($paused,$now+10)===null,'paused has no schedule');
    $s->membership('@pid:123',false);$s->membership('@pid:123',true);must31($s->own('@pid:123')['status']==='paused','membership restoration preserves member pause');
    $paused=$s->own('@pid:123');
    $updated=$s->save('@pid:123',array_replace($prefs,['revision'=>(string)$paused['revision'],'email'=>'','digest_hour'=>'10']),'alpha','configure');
    must31($updated['status']==='paused'&&$updated['preferences']['digest_hour']===10,'preferences editable without resuming');
    deny31(fn()=>$s->setNotificationsPaused('@pid:123',false,$before['revision'],$now+20));
    $s->setNotificationsPaused('@pid:123',false,$updated['revision'],$now+20);
    $resumed=$s->own('@pid:123');must31($resumed['status']==='active'&&$resumed['email_set'],'resume without verification');
    must31(Planner::slot($resumed,$now+20)===null,'resume does not create past due slot');
    $perf=$s->performance();$at=time();$perf->record([['generation_ms',100],['generation_ms',300],['digest_accepted',1]],$at,$id);
    $stats=$perf->summary($at,7)['stats'];must31(($stats['generation_ms']['n']??0)===2&&(float)$stats['generation_ms']['avg']===200.0&&(float)$stats['generation_ms']['maximum']===300.0,'persisted timing summary');
    must31(($stats['planning_run_ms']['n']??0)>0,'real planning execution timing');
    echo "PASS G3.1 advanced local schedules, DST, cross-preset dedupe, missing-rating deferral and change detection, queued cancellation, paused edits/resume, historical timing\n";
}finally{clean31($tmp);}
