<?php
declare(strict_types=1);
use P2K\EmailAlerts\{Registry,Planner};
require __DIR__.'/pra_b3_v21611.php';
require dirname(__DIR__).'/server/emailalerts/src/Planner.php';
function mustC(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('FAIL C '.$why);}
function rejectsC(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException('FAIL C '.$why);}
function cleanC(string $p):void{if(is_dir($p)){foreach(array_diff(scandir($p),['.','..']) as $n)cleanC($p.'/'.$n);rmdir($p);}else unlink($p);}
$tmp=sys_get_temp_dir().'/pra-c-'.bin2hex(random_bytes(6));mkdir($tmp,0700);mkdir($tmp.'/web',0700);
try{
 $now=strtotime('2026-12-14 08:15:00 UTC');$stamp=gmdate('Y-m-d H:i:s',$now);
 $db->prepare('UPDATE p2k_g_players SET stats_checked_at=?')->execute([$stamp]);
 $db->prepare('UPDATE p2k_g_state SET last_roster_fetch=?')->execute([$stamp]);
 $db->prepare('UPDATE p2k_g_matches SET last_verified_at=?')->execute([$stamp]);
 $registry=Registry::initialize($tmp.'/web');$registry->setEnrollment(true,'admin');
 $p=['frequency'=>'daily','critical'=>'1','category'=>'all','variants'=>['standard','chess960'],'all_times'=>true,'timezone'=>'Europe/Paris','consent'=>'1','email'=>'secret@example.invalid','revision'=>'0'];
 foreach([['123','alpha',1748,1757,1,[]],['124','beta',1748,1757,1,['frequency'=>'weekly']],['125','gamma',1748,1757,1,['frequency'=>'critical']],['126','delta',100,100,1,['critical'=>'0']],['127','epsilon',1748,1757,1,['critical'=>'0']],['128','former',1748,1757,0,[]]] as [$id,$name,$rating,$r960,$member,$prefs]){
     $registry->save('@pid:'.$id,array_replace($p,$prefs),$name);
     if($id!=='123'){
         $db->prepare("INSERT INTO p2k_g_players VALUES(?,?,?,?,'basic',?,?,?)")->execute([$id,$name,$name,$member,$rating,$r960,$stamp]);
         $db->prepare("INSERT INTO p2k_g_player_aliases VALUES(?,?,'2020-01-01 00:00:00')")->execute([$id,$name]);
     }
 }
 fixtureClubSeed($db,$now);
 // Test-only verified statuses; there is deliberately NO application method
 // to activate an unverified recipient in PRA-C.
 $private=new PDO('sqlite:'.Registry::privateRoot($tmp.'/web').'/registry/subscriptions.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $private->exec("UPDATE subscriptions SET status='active' WHERE player_id<>'124';UPDATE subscriptions SET consented_at='2026-12-01T00:00:00+00:00'");
 $planner=new Planner($registry,$db);$ledger=$planner->ledger();
 mustC(!$ledger->automatic()&&$planner->scheduled($now,microtime(true)+5)['status']==='paused','default pause');
 $slot=Planner::slot($registry->own('@pid:123'),$now);
 mustC($slot['key']==='daily:2026-12-14'&&$slot['due']===strtotime('2026-12-14 07:00 UTC'),'winter daily local time');
 $slot=Planner::slot($registry->own('@pid:124'),$now);
 mustC($slot['key']==='weekly:2026-12-14'&&$slot['due']===strtotime('2026-12-14 07:00 UTC'),'winter weekly local time');
 mustC(Planner::slot($registry->own('@pid:123'),strtotime('2026-12-14 06:59 UTC'))===null,'before local due');
 $summer=$registry->own('@pid:123');$summer['consented_at']='2026-01-01T00:00:00Z';
 mustC(Planner::slot($summer,strtotime('2026-07-06 06:15 UTC'))['due']===strtotime('2026-07-06 06:00 UTC'),'DST local 08:00');
 $summer['preferences']['timezone']='';mustC(Planner::slot($summer,strtotime('2026-07-06 08:15 UTC'))['due']===strtotime('2026-07-06 08:00 UTC'),'UTC fallback');
 $summer['consented_at']='2026-07-06T08:01:00Z';mustC(Planner::slot($summer,strtotime('2026-07-06 08:15 UTC'))===null,'no pre-consent slot');
 mustC(Planner::slot($registry->own('@pid:125'),$now)===null,'critical-only no schedule');
 $finish=static function(Planner $p,int $id,int $now):array{
     for($i=0;$i<30;$i++){
         $run=$p->step($id,$now,microtime(true)+10,2);
         if(!in_array($run['status'],['building','authorizing','reviewing'],true))return $run;
     }
     throw new RuntimeException('Run failed to finish bounded slices');
 };
 $preview=$planner->start('digest_preview',[],'','admin',$now);
 $partial=$planner->step($preview,$now,microtime(true)+10,2);
 mustC($partial['status']==='building'&&(int)$partial['checked']===2,'bounded first checkpoint');
 // New Registry/Planner instances use persisted cursor and records.
 $registry=Registry::open($tmp.'/web');$planner=new Planner($registry,$db);$ledger=$planner->ledger();
 $run=$finish($planner,$preview,$now);$counts=$ledger->counts($preview);
 mustC($run['status']==='previewed'&&(int)$run['checked']===6,'resume exactly six subscribers');
 mustC(($counts['preview_active']??0)===2&&($counts['preview_pending']??0)===1&&!isset($counts['planned']),'digest preview only '.json_encode($counts));
 mustC($registry->own('@pid:128')['status']==='suspended_membership','membership departure discovered');
 $due=$planner->start('digest',[],'','admin',$now);
 $finish($planner,$due,$now);$counts=$ledger->counts($due);
 mustC(($counts['planned']??0)===2&&($counts['preview_pending']??0)===1&&($counts['empty']??0)===1,'due, no empty digest and pending segregation '.json_encode($counts));
 $again=$planner->start('digest',[],'','admin',$now);
 $finish($planner,$again,$now);mustC($ledger->counts($again)===[],'persistent period dedupe including pending preview and empty receipt');
 rejectsC(fn()=>$planner->start('critical',['999999'],'','admin',$now),'invalid match ID');
 $critical=$planner->start('critical',['201','205'],'Join if you can <safe>','admin',$now);
 rejectsC(fn()=>$ledger->approve($critical,'admin',$now),'cannot approve before complete preview');
 $finish($planner,$critical,$now);$counts=$ledger->counts($critical);
 mustC(($counts['candidate']??0)===2&&($counts['preview_pending']??0)===1&&!isset($counts['planned']),'critical opt-in audience '.json_encode($counts));
 $names=$ledger->campaignNames($critical);
 mustC(!empty($names['201'])&&!empty($names['205']),'PRA-D selected match names persist');
 $diagnostics=$ledger->campaignDiagnostics($critical);
 $excluded=array_column($diagnostics,'reason','username');
 mustC(($excluded['delta']??'')==='Critical calls not selected'&&($excluded['epsilon']??'')==='Critical calls not selected'&&isset($excluded['former']),'PRA-D individual exclusions and unresolved membership');
 $first=$ledger->plans($critical)[0];
 mustC($ledger->plan($critical,(int)$first['id'])['record_key']===$first['record_key']&&$ledger->plan($due,(int)$first['id'])===null,'PRA-D run-bound preview lookup');
 mustC(!str_contains(json_encode($diagnostics),'secret@example.invalid'),'PRA-D diagnostic privacy');
 $db->exec("UPDATE p2k_g_matches SET registration_locked=1 WHERE match_id=205; INSERT INTO p2k_g_match_players VALUES(201,'gamma',1,1748)");
 $attest(201); // Simulate a successful acquisition of the changed registration roster.
 $ledger->approve($critical,'admin',$now);
 $finish($planner,$critical,$now);
 $counts=$ledger->counts($critical);
 mustC(($counts['planned']??0)===1&&($counts['cancelled']??0)===1&&($counts['preview_pending']??0)===1,'approval revalidates active audience, pending stays preview '.json_encode($counts));
 $plans=$ledger->plans($critical);
 $active=array_values(array_filter($plans,fn($x)=>$x['status']==='planned'));
 mustC($active[0]['username']==='alpha'&&array_column($active[0]['matches'],'matchId')===['201'],'approval cannot enlarge frozen audience or include locked match');
 $duplicate=$planner->start('critical',['201'],'','admin',$now);
 $finish($planner,$duplicate,$now);$ledger->approve($duplicate,'admin',$now);$finish($planner,$duplicate,$now);
 mustC(($ledger->counts($duplicate)['planned']??0)===0&&($ledger->counts($duplicate)['cancelled']??0)===1,'critical cooldown/dedupe');
 $registry->unsubscribe('@pid:123');
 mustC(($ledger->counts($critical)['planned']??0)===0&&($ledger->counts($due)['planned']??0)===1&&!$registry->own('@pid:123')['email_set'],'unsubscribe cancels immediately');
 $registry->unsubscribe('@pid:124');
 mustC(($ledger->counts($critical)['preview_pending']??0)===0&&($ledger->counts($due)['preview_pending']??0)===0,'pending withdrawal invalidates preview');
 $db->exec("UPDATE p2k_g_players SET current_member=0 WHERE username_key='epsilon'");
 $ledger->startReview($due,'admin',$now);$finish($planner,$due,$now);
 mustC(($ledger->counts($due)['planned']??0)===0&&$registry->own('@pid:127')['status']==='suspended_membership','departure during revalidation');
 $ledger->cancel($critical,'admin',$now);mustC($ledger->run($critical)['status']==='cancelled','manual cancel');
 $ledger->setAutomatic(true,'admin',$now);
 mustC($planner->scheduled($now,microtime(true)+5)['status']==='current','automatic completed-scan cooldown');
 $out=$planner->scheduled($now+901,microtime(true)+10);
 mustC(in_array($out['status'],['completed','building','no_due'],true),'enabled automatic scheduled planning or proven no-due check');
 $emptyRoot=$tmp.'/empty-web';mkdir($emptyRoot,0700);$emptyRegistry=Registry::initialize($emptyRoot);
 $emptyPlanner=new Planner($emptyRegistry,new PDO('sqlite::memory:'));
 $emptyPlanner->ledger()->setAutomatic(true,'admin',$now);
 $out=$emptyPlanner->scheduled($now,microtime(true)+5);
 mustC($out['status']==='no_due'&&$emptyPlanner->ledger()->recent()===[]&&$emptyPlanner->ledger()->digestCheck()['status']==='no_due','no due periods creates no run and needs no Green schema');
 mustC(Planner::nextDue($registry->own('@pid:124'),$now)===strtotime('2026-12-21 07:00 UTC'),'next weekly date follows local schedule');
 $ledger->setAutomatic(false,'admin',$now);
 $cfg=$tmp.'/web/server/team-points/config';mkdir($cfg,0700,true);file_put_contents($cfg.'/config.local.php','<?php return [];');
 putenv('P2K_TP_CONFIG='.$cfg.'/config.local.php');
 mustC(Planner::maintenance($db,Registry::CLUB,microtime(true)+10)['status']==='paused','existing CLI physical-root integration');
 mustC(Planner::maintenance($db,'another-club',microtime(true)+10)['status']==='not_applicable','club isolation');
 putenv('P2K_TP_CONFIG');
 $all=json_encode([$ledger->recent(),$ledger->plans($critical),$ledger->events($critical)]);
 mustC(!str_contains($all,'secret@example.invalid')&&!str_contains($all,'email_cipher'),'no private address in plan ledger');
 mustC(!Registry::diagnostics($tmp.'/web')['delivery_enabled'],'delivery never enabled');
 echo "PASS PRA-C local DST scheduling, persistent keyset resume, period/critical dedupe, empty suppression, explicit approval, pending/verified separation, frozen audience revalidation, membership and withdrawal cancellation, physical-root CLI and privacy\n";
}finally{cleanC($tmp);}
