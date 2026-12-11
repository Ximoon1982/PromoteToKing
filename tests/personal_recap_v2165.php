<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points/src/bootstrap.php';
require_once __DIR__.'/../server/shared/FilesystemCache.php';
use P2K\TeamPoints\PersonalRecap\{Metrics,Store,Comparison,Reference};
function check(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$c=new PDO('sqlite::memory:');$a=new PDO('sqlite::memory:');foreach([$c,$a] as $db)$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$c->exec("CREATE TABLE p2k_tp_members(club_slug TEXT,username_key TEXT,username TEXT,avatar_url TEXT,current_member INT,joined_at TEXT);
INSERT INTO p2k_tp_members VALUES('p2k','ximoon','ximoon',NULL,1,'2024-01-15 10:00:00'),('p2k','former','former',NULL,0,'2024-01-01 00:00:00');
CREATE TABLE p2k_miac_canonical_map(club_slug TEXT,username_key TEXT,canonical_username_key TEXT,conflict INT);
INSERT INTO p2k_miac_canonical_map VALUES('p2k','ximoon','ximoon',0),('p2k','old','ximoon',0);
CREATE TABLE p2k_tp_match_metadata(club_slug TEXT,match_id INT,match_name TEXT,opponent_slug TEXT,opponent_name TEXT,is_league INT,rules TEXT,board_count INT,end_time TEXT,result TEXT,is_void INT,status TEXT,start_time TEXT);
INSERT INTO p2k_tp_match_metadata VALUES('p2k',1,'TCMAC R1','opponent','Opponent',1,'chess',42,'2026-12-10 21:00:00','loss',0,'finished','2026-01-02 00:00:00'),('p2k',2,'Void','other','Other',0,'chess',9,NULL,'unknown',1,'in_progress','2026-01-02 00:00:00'),('p2k',3,'TCMAC R2','club3','Club 3',1,'chess',180,NULL,'unknown',0,'in_progress','2026-12-01 00:00:00'),('p2k',4,'Other','club4','Club 4',NULL,'chess',12,'2026-02-01 00:00:00','unknown',0,'finished','2025-12-20 00:00:00'),('p2k',5,'Before','club5','Club 5',0,'chess',60,'2025-12-30 00:00:00','win',0,'finished','2025-12-01 00:00:00');
CREATE TABLE p2k_tp_point_events(club_slug TEXT,username_key TEXT,game_url TEXT,game_end_utc TEXT,points REAL,match_id INT,board_url TEXT);
INSERT INTO p2k_tp_point_events VALUES
('p2k','old','prior','2025-12-31 23:59:59',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','old','start','2026-01-01 00:00:00',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','end','2026-12-10 23:59:59',0.5,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','next','2026-12-11 00:00:00',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','void','2026-06-01 00:00:00',1,2,'https://api.chess.com/pub/match/2/1');
CREATE TABLE p2k_tp_participations(club_slug TEXT,username_key TEXT,match_id INT,board_url TEXT);
INSERT INTO p2k_tp_participations VALUES('p2k','ximoon',1,'https://api.chess.com/pub/match/1/1'),('p2k','old',1,'https://api.chess.com/pub/match/1/1'),('p2k','ximoon',2,'https://api.chess.com/pub/match/2/1'),('p2k','ximoon',3,'https://api.chess.com/pub/match/3/1'),('p2k','ximoon',4,'https://api.chess.com/pub/match/4/1'),('p2k','ximoon',5,'https://api.chess.com/pub/match/5/1');
CREATE TABLE p2k_g_match_players(match_id INT,board_no INT,username_key TEXT,is_p2k INT);
INSERT INTO p2k_g_match_players VALUES(1,1,'opponentplayer',0),(3,1,'opponent2',0),(4,1,'opponent3',0),(5,1,'oldopponent',0),(1,1,'old',1),(3,1,'ximoon',1),(4,1,'ximoon',1);
CREATE TABLE p2k_g_matches(match_id INT,time_control TEXT,max_rating INT,max_rating_state TEXT,min_rating INT,rules TEXT,club_verified INT,verified_club_slug TEXT);
INSERT INTO p2k_g_matches VALUES(1,'1/86400',1800,'capped',0,'chess',1,'p2k'),(3,'3 days/move',NULL,'open',0,'chess960',1,'p2k');
CREATE TABLE p2k_g_games(match_id INT,board_no INT,game_url TEXT,start_epoch INT);
INSERT INTO p2k_g_games VALUES(1,1,'game-a',1767225600),(3,1,'game-b',1796083200),(4,1,'carry-game',1767312000),(3,1,'unknown-start',NULL);");
$a->exec("CREATE TABLE p2k_lr_attributions(club_slug TEXT,file_id INT,source_row_no INT,canonical_username_key TEXT,conflict INT);
CREATE TABLE p2k_lr_source_rows(club_slug TEXT,file_id INT,source_row_no INT,score REAL,games INT,wins INT,draws INT,losses INT,rank_value INT,raw_username_key TEXT,streak INT);
CREATE TABLE p2k_lr_files(club_slug TEXT,id INT,status TEXT,effective_event_date TEXT,event_date_precision TEXT,arena_id INT,actual_event_date TEXT,uploaded_at TEXT);
INSERT INTO p2k_lr_files VALUES('p2k',1,'processed','2025-12-31','known',1,NULL,'2025-12-31'),('p2k',2,'processed','2026-12-10','known',2,NULL,'2026-12-10'),('p2k',3,'processed','2026-12-11','known',3,NULL,'2026-12-11'),('p2k',4,'processed','2026-11-30','upload-fallback',4,NULL,'2026-11-30'),('p2k',5,'processed','2026-12-12','upload-fallback',5,NULL,'2026-12-12'),('p2k',6,'processed',NULL,'upload-fallback',6,NULL,NULL);
CREATE TABLE p2k_lr_arena_acquisition(club_slug TEXT,arena_id INT,event_date TEXT,date_precision TEXT,pairings_next_page INT,pairings_total_pages INT,game_count INT);
INSERT INTO p2k_lr_arena_acquisition VALUES('p2k',5,'2026-12-09','arena-machine',3,2,2),('p2k',6,NULL,'unknown',1,3,1);
CREATE TABLE p2k_lr_arena_games(club_slug TEXT,arena_id INT,white_username_key TEXT,black_username_key TEXT,result TEXT);
INSERT INTO p2k_lr_arena_games VALUES('p2k',5,'old','opponent1','1 - 0'),('p2k',5,'opponent2','old','½ - ½'),('p2k',6,'ximoon','opponent3','1 - 0');
CREATE TABLE p2k_lr_arena_players(club_slug TEXT,result_club_slug TEXT,arena_id INT,username_key TEXT,score REAL,wins INT,draws INT,losses INT,rank_value INT);
INSERT INTO p2k_lr_arena_players VALUES('p2k','p2k',4,'ximoon',20,7,2,1,3),('p2k','p2k',2,'ximoon',15,99,0,0,1),('p2k','other',5,'ximoon',10,1,0,0,2);
INSERT INTO p2k_lr_attributions VALUES('p2k',1,1,'ximoon',0),('p2k',2,1,'ximoon',0),('p2k',3,1,'ximoon',0),('p2k',4,1,'ximoon',0);
INSERT INTO p2k_lr_source_rows VALUES('p2k',1,1,45,5,3,1,1,4,'old',2),('p2k',2,1,15,7,5,1,1,2,'ximoon',4),('p2k',3,1,70,7,5,1,1,1,'ximoon',5),('p2k',4,1,20,NULL,NULL,NULL,NULL,NULL,'ximoon',3),('p2k',5,1,10,NULL,NULL,NULL,NULL,NULL,'old',NULL),('p2k',6,1,5,NULL,NULL,NULL,NULL,NULL,'ximoon',NULL);
CREATE TABLE p2k_an_achievement_unlocks(club_slug TEXT,username_key TEXT,achievement_key TEXT,earned_at TEXT,earned_at_precision TEXT);
INSERT INTO p2k_an_achievement_unlocks VALUES('p2k','ximoon','live-rank-pawn','2026-11-30 00:00:00','mca-upload-fallback');");
$m=new Metrics($c,$a,'p2k');$d=$m->compute('XIMOON');
check($d['daily']['points']===1.5&&$d['daily']['games']===2,'UTC boundary/alias/void');
check($d['daily']['rank_start']['points']===1.0&&$d['daily']['rank_end']['points']===2.5,'rank balance');
check($d['daily']['matches']===1&&$d['daily']['matches_started']===2&&$d['daily']['matches_played']===3&&$d['daily']['matches_finished']===2&&$d['daily']['team_losses']===1&&$d['daily']['team_unknown']===1,'distinct participation and loss');
check($d['daily']['unique_opponents']===3&&$d['daily']['opposing_clubs']===3&&$d['daily']['league_matches']===2&&$d['daily']['unclassified_matches']===1&&$d['daily']['largest_match']['boards']===180,'opponents and league');
check($d['schema']===4&&$d['arena']['points']===45.0&&$d['arena']['rank_start']['points']===45.0&&$d['arena']['rank_end']['name']==='Live Pawn','arena cutoff, discovered date override, missing attribution alias and rank');
check($d['arena']['approximate_arenas']===1&&$d['arena']['approximate_points']===20.0&&$d['arena']['results_covered']===3&&$d['arena']['scraped_results_used']===1&&$d['arena']['pairing_results_used']===1&&$d['arena']['games']===19&&$d['arena']['wins']===13,'coverage, no duplicate WDL, scraped fallback');
check($d['arena']['undated_arenas']===1&&$d['arena']['undated_points']===5.0&&$d['arena']['rank_end']['estimated']&&$d['arena']['rank_end']['verified_points']===70.0,'date precision and verified balance');
check($d['activity']['daily']['2026-01-01']===1&&$d['activity']['arena']['2026-12-09']===1&&!isset($d['activity']['arena']['2026-11-30']),'daily calendar and precise arena days');
$other=$d;$other['daily']['points']=0.5;$other['daily']['games']=1;$ref=Comparison::reference([$d,$other]);$comp=Comparison::apply($d,$ref)['comparison'];check($comp['axes']['daily_points']['percentile']===75.0&&$comp['axes']['consistency']['percentile']===50.0&&$comp['axes']['arena']['percentile']===null,'cohort percentiles and missing axes');
check($m->member('former')===null&&count($m->members())===1,'membership');
check(!in_array(false,$d['checks'],true)&&count($d['checks'])>=15,'all recap invariants');
check($d['seniority']['joined']==='2024-01-15'&&$d['seniority']['years']===2&&$d['seniority']['months']===10&&$d['seniority']['days']===25&&$d['seniority']['rank']===1,'calendar seniority from real club joining date');
check($d['daily']['league_started']===2&&$d['daily']['friendly_started']===0&&$d['daily']['league_finished']===1&&$d['daily']['league_team_losses']===1,'separate started league and finished team populations');
check($d['daily']['formats']['rating_limit']===['U1800'=>1,'Open'=>1]&&$d['daily']['formats']['time_control']===['1 day/move'=>1,'3 days/move'=>1]&&$d['daily']['formats']['rules']===['Standard'=>1,'Chess960'=>1],'canonical match formats');
check($d['daily']['games_started_recorded']===3&&$d['daily']['started_opponents']===2&&$d['daily']['started_clubs']===2&&$d['daily']['largest_started_match']['boards']===180,'actual game starts, started opposition only');
check($d['daily']['ongoing_at_cutoff']===1&&$d['daily']['carried_in']===1,'cutoff status and carried-in match');
check($d['arena']['best_streak']===4&&$d['arena']['streak_covered']===2&&$d['arena']['best_score']===20.0,'period-only reported arena streak');
check($d['daily']['progression'][0]['points']===2.0&&end($d['daily']['progression'])['points']===2.5,'dated career history');
check(count($d['arena']['milestones'])===1&&$d['arena']['milestones'][0]['achievement']&&$d['arena']['milestones'][0]['date']==='2026-11-30'&&$d['arena']['milestones'][0]['precision']==='mca-upload-fallback','rank achievement date and precision');
$c->exec("INSERT INTO p2k_tp_members VALUES('p2k','tied','tied',NULL,1,'2024-01-15 11:00:00'),('p2k','older','older',NULL,1,'2024-01-02 00:00:00'),('p2k','missing','missing',NULL,1,NULL)");
$sen=$m->compute('ximoon')['seniority'];check($sen['rank']===null&&$sen['known_rank']===2&&$sen['known_members']===3,'unknown dates must not imply exact rank');
check($m->seniorityFor('tied')['known_rank']===3,'same day later timestamp must rank later');
$c->exec("UPDATE p2k_tp_members SET joined_at='2024-01-15 09:59:59' WHERE username_key='tied'");
check($m->seniorityFor('ximoon')['known_rank']===3,'same day earlier timestamp must rank earlier');
$c->exec("UPDATE p2k_tp_members SET joined_at='2024-01-15 10:00:00' WHERE username_key='tied'");
check($m->seniorityFor('tied')['known_rank']===2,'genuine same-second tie');
$c->exec("DELETE FROM p2k_tp_members WHERE username_key IN ('tied','older','missing')");

$c->exec("INSERT INTO p2k_tp_members VALUES('p2k','second','second',NULL,1,'2025-01-01 00:00:00')");
$c->exec("INSERT INTO p2k_tp_members VALUES('p2k','inactive','inactive',NULL,1,'2025-01-02 00:00:00')");
$c->exec("INSERT INTO p2k_tp_point_events VALUES('p2k','second','second-game','2026-01-01 10:00:00',0.5,1,'https://api.chess.com/pub/match/1/1')");
// Same-day duplicate game aliases, losses on another day and multiple
// canonical arena source rows for one file must not multiply activity days.
$c->exec("INSERT INTO p2k_miac_canonical_map VALUES('p2k','second-old','second',0)");
$c->exec("INSERT INTO p2k_tp_point_events VALUES('p2k','second-old','second-game','2026-01-01 10:00:00',0.5,1,'https://api.chess.com/pub/match/1/1'),('p2k','second','second-loss','2026-01-02 10:00:00',0,1,'https://api.chess.com/pub/match/1/1')");
$a->exec("INSERT INTO p2k_lr_source_rows VALUES('p2k',2,2,1,1,1,0,0,4,'second',1),('p2k',2,3,2,1,1,0,0,5,'second-old',1)");
$a->exec("INSERT INTO p2k_lr_attributions VALUES('p2k',2,2,'second',0)");
$second=$m->compute('second');
check($second['arena']['arenas']===1&&$second['arena']['points']===3.0,'canonical arena file counted once across aliases');
check(Comparison::values($second)['activity']===2.0&&Comparison::values($second)['consistency']===3.0,'deduplicated completed games, including a zero-score day');
check(Comparison::values($d)['consistency']===3.0&&Comparison::values($d)['arenas']===3.0,'overlapping daily and arena dates count once; approximate and undated days excluded');
$reference=(new Reference($c,$a,'p2k'))->build();$actual=Comparison::apply($d,$reference)['comparison'];
check($reference['axes']===Comparison::reference([$d,$second])['axes'],'independent reference matches saved-recap aggregation for every axis');
check($reference['members']===2&&$reference['source']==='independent-club-reference'&&$actual['ready']&&$actual['axes']['daily_points']['percentile']===75.0&&$actual['axes']['arenas']['percentile']===75.0&&$actual['axes']['arena']['percentile']===null,'independent radar with no generated campaign');
$c->exec("DELETE FROM p2k_tp_members WHERE username_key IN ('second','inactive')");

try{Metrics::key('../outside');throw new RuntimeException('accepted path traversal');}catch(InvalidArgumentException){}
$root=sys_get_temp_dir().'/pyr-'.bin2hex(random_bytes(6));$store=new Store($root);
try{
  file_put_contents($root.'/campaign.json',json_encode(['members'=>['ximoon'],'done'=>['ximoon'=>'yesterday'],'errors'=>[],'published'=>true]));file_put_contents($root.'/member-ximoon.json',json_encode(['schema'=>3]));check($store->get('ximoon')===null&&$store->status()['completed']===0&&!$store->status()['published'],'invalidate revision 3 without deleting cohort');
  $store->record('ximoon');$store->record('XIMOON');check($store->views()['ximoon']['views']===2,'named access');
  if(gmdate('Y-m-d')>=Metrics::EXCLUSIVE){
    $s=$store->start($m->members());check($s['remaining']===1&&!$s['published'],'campaign');
    $s=$store->step($m,'ximoon');check($s['completed']===1&&$s['remaining']===0,'checkpoint');
    $store=new Store($root);check($store->get('ximoon')['daily']['games']===2&&$store->status()['completed']===1,'resume persisted');
    check($store->publication(true)['published']===true,'publication gate');
    $store->publication(false);
  }else{try{$store->start($m->members());throw new RuntimeException('early campaign accepted');}catch(RuntimeException $e){check(str_contains($e->getMessage(),'cutoff'),'cutoff gate');}}
}finally{foreach(glob($root.'/*')?:[] as $f)unlink($f);if(is_file($root.'/.htaccess'))unlink($root.'/.htaccess');rmdir($root);}
// Explicitly verify an inactive, a daily-only and an arena-only comparison member.
$dailyOnly=$d;$dailyOnly['arena']=array_replace($dailyOnly['arena'],['points'=>0.0,'arenas'=>0,'undated_arenas'=>0,'approximate_arenas'=>0]);$dailyOnly['activity']['arena']=[];
$arenaOnly=$d;$arenaOnly['daily']=array_replace($arenaOnly['daily'],['points'=>0.0,'games'=>0,'league_games'=>0]);$arenaOnly['activity']['daily']=[];$arenaOnly['arena']=array_replace($arenaOnly['arena'],['points'=>20.0,'arenas'=>2,'undated_arenas'=>0,'approximate_arenas'=>0]);
$inactive=$arenaOnly;$inactive['arena']['points']=0.0;$inactive['arena']['arenas']=0;$inactive['activity']['arena']=[];
check(Comparison::values($dailyOnly)['consistency']===2.0&&Comparison::values($arenaOnly)['consistency']===2.0,'single-discipline active days');
$activeRef=Comparison::reference([$dailyOnly,$arenaOnly,$inactive]);
check($activeRef['members']===2&&$activeRef['axes']['daily_points']===[1.5]&&$activeRef['axes']['arena']===[20.0]&&count($activeRef['axes']['activity'])===2&&$activeRef['axes']['arenas']===[0.0,2.0]&&$activeRef['axes']['consistency']===[2.0,2.0],'common annual activity and arena count, discipline-specific point cohorts');
$both=$dailyOnly;$both['daily']['points']=0.5;$both['arena']['points']=10.0;$both['arena']['arenas']=3;$both['activity']['arena']=['2026-12-09'=>2,'2026-12-10'=>1];
$both2=$both;$both2['daily']['points']=2.0;$both2['arena']['points']=0.0;
$uncertain=$both;$uncertain['daily']['points']=3.0;$uncertain['arena']['points']=25.0;$uncertain['arena']['undated_arenas']=1;
$cohort=Comparison::reference([$dailyOnly,$arenaOnly,$inactive,$both,$both2,$uncertain]);
$signature=Comparison::apply($both,$cohort)['comparison'];
check($signature['members']===5&&$signature['axes']['activity']['members']===5&&$signature['axes']['daily_points']['members']===4&&$signature['axes']['arena']['members']===2,'unequal eligible cohorts, undated arena exclusion');
check($signature['axes']['daily_points']['percentile']===12.5&&$signature['axes']['arena']['percentile']===25.0,'discipline percentile uses exact eligible values');
$oldRef=$cohort;$oldRef['revision']=2;$oldRef['axes']['daily_points']=[0.0,0.5,1.5,2.0,3.0];$oldRef['axes']['arena']=[0.0,0.0,10.0,20.0];
check($signature['axes']['arenas']['members']===5&&$signature['axes']['arenas']['percentile']===70.0&&$signature['axes']['consistency']['value']===3.0&&$signature['axes']['consistency']['percentile']===70.0,'arena count and unique activity days compared with all positive annual contributors');
check($cohort['axes']['arenas']===[0.0,2.0,3.0,3.0,3.0]&&$cohort['axes']['consistency']===[2.0,2.0,3.0,3.0,3.0],'zero-score arena participation retained for active daily scorer');
check(!isset($signature['axes']['performance'],$signature['axes']['diversity']),'only requested radar metrics remain');
$missingDates=$both;unset($missingDates['activity']);check(Comparison::values($missingDates)['consistency']===null,'missing activity evidence not fabricated');
check(Comparison::upgrade($oldRef)===null,'revision 2 cannot reconstruct new axes');$oldRef['revision']=3;check(Comparison::upgrade($oldRef)===null&&Comparison::apply($both,$oldRef)['comparison']['axes']['arenas']['percentile']===null,'revision 3 cannot reconstruct new axes');
foreach([[' daily ',null,'Standard'],['','chess960','Chess960'],['unknown','chess','Standard'],['960','daily','Chess960'],[null,null,'Unknown']] as [$green,$projected,$expected])check(Metrics::matchVariant($green,$projected)===$expected,'variant aliases and fallback');
$oldRecap=$d;$oldRecap['daily']['formats']['rules']=['Unknown'=>2];
$c->exec("UPDATE p2k_g_matches SET rules='' WHERE match_id=1");$c->exec("UPDATE p2k_tp_match_metadata SET rules='daily' WHERE match_id=1");
$c->exec("UPDATE p2k_g_matches SET rules=' 960 ' WHERE match_id=3");
$fixed=$m->refreshVariantBreakdown($oldRecap);
check($fixed['daily']['formats']['rules']===['Standard'=>1,'Chess960'=>1]&&$fixed['daily']['variant_refresh']==='read-only-metadata','saved variant correction on read');
check($m->compute('ximoon')['daily']['formats']['rules']===['Standard'=>1,'Chess960'=>1],'fresh computation normalized variants');
$c->exec("UPDATE p2k_g_matches SET rules=NULL WHERE match_id=3");$c->exec("UPDATE p2k_tp_match_metadata SET rules=NULL WHERE match_id=3");
$partial=$m->refreshVariantBreakdown($oldRecap);check($partial['daily']['formats']['rules']===['Standard'=>1,'Unknown'=>1],'missing metadata not fabricated');
$oldRecap['daily']['matches_started']=99;check($m->refreshVariantBreakdown($oldRecap)['daily']['variant_refresh']==='cohort-mismatch','changed count does not replace frozen totals');
check(Comparison::apply($d,['schema'=>4,'members'=>9,'axes'=>[]])['comparison']['members']===0,'stale full-population reference rejected');
// Migrate a completed published campaign in bounded steps without rewriting any recap.
$repairRoot=sys_get_temp_dir().'/pyr-repair-'.bin2hex(random_bytes(6));$repair=new Store($repairRoot);
try{
  $keys=[];$done=[];for($i=0;$i<101;$i++){$k='player'.$i;$keys[]=$k;$done[$k]='saved';$recap=$i===100?$inactive:$dailyOnly;$recap['member']=$k;file_put_contents($repairRoot.'/member-'.$k.'.json',json_encode($recap));}
  file_put_contents($repairRoot.'/campaign.json',json_encode(['schema'=>4,'members'=>$keys,'done'=>$done,'errors'=>[],'published'=>true]));
  file_put_contents($repairRoot.'/comparison.json',json_encode(['schema'=>4,'revision'=>3,'members'=>101,'axes'=>[]]));
  file_put_contents($repairRoot.'/comparison-upgrade.json',json_encode(['identity'=>hash('sha256',json_encode([3,$keys,$done],JSON_THROW_ON_ERROR)),'cursor'=>100,'reference'=>['schema'=>4,'revision'=>3,'members'=>999,'axes'=>[]]]));
  $repair->record('player0');$memberHash=hash_file('sha256',$repairRoot.'/member-player0.json');$campaignHash=hash_file('sha256',$repairRoot.'/campaign.json');
  check($repair->status()['comparison_pending']&&$repair->status()['comparison_cursor']===0,'old reference and stale partial checkpoint detected');
  rename($repairRoot.'/member-player0.json',$repairRoot.'/member-player0.saved');$missingRejected=false;try{$repair->repairComparison();}catch(RuntimeException $e){$missingRejected=str_contains($e->getMessage(),'incomplete');}
  check($missingRejected&&$repair->status()['comparison_cursor']===0&&$repair->status()['published'],'missing member cannot advance checkpoint or unpublish');rename($repairRoot.'/member-player0.saved',$repairRoot.'/member-player0.json');
  $state=$repair->repairComparison();check($state['comparison_pending']&&$state['comparison_cursor']===100&&$state['published'],'bounded repair checkpoint');
  $repair=new Store($repairRoot);$state=$repair->repairComparison();$new=json_decode(file_get_contents($repairRoot.'/comparison.json'),true);
  check(!$state['comparison_pending']&&$state['published']&&$new['members']===100&&Comparison::qualified($new),'resumed repair publishes new comparison atomically');
  check(hash_file('sha256',$repairRoot.'/member-player0.json')===$memberHash&&hash_file('sha256',$repairRoot.'/campaign.json')===$campaignHash&&$repair->views()['player0']['views']===1,'preserved member, campaign, access history');
  check($new['axes']['arenas']===array_fill(0,100,0)&&$new['axes']['consistency']===array_fill(0,100,2),'new axes built from saved data, inactive member excluded');
  check(!$repair->repairComparison()['comparison_pending'],'completed repair is idempotent');
}finally{foreach(glob($repairRoot.'/*')?:[] as $f)unlink($f);if(is_file($repairRoot.'/.htaccess'))unlink($repairRoot.'/.htaccess');rmdir($repairRoot);}
// PYR9: explicit departures, never infer departure from a generation error.
$c->exec("INSERT INTO p2k_tp_members VALUES('p2k','former2','former2',NULL,0,'2024-01-01'),('p2k','old','old',NULL,0,'2024-01-01'),('p2k','conflicted','conflicted',NULL,0,'2024-01-01'),('p2k','active-error','active-error',NULL,1,'2024-01-01'),('p2k','former-done','former-done',NULL,0,'2024-01-01'),('other-club','missing','missing',NULL,0,'2024-01-01')");
$c->exec("INSERT INTO p2k_miac_canonical_map VALUES('p2k','conflicted','conflicted',1)");
check($m->confirmedDepartures(['former','former2','old','conflicted','active-error','missing'])===['former','former2'],'only explicit inactive roster rows; active alias, conflicts, missing and cross-club rows retained');
$pubRoot=sys_get_temp_dir().'/pyr-publication-'.bin2hex(random_bytes(6));$pub=new Store($pubRoot);
try{
  $keys=[];$done=[];$hashes=[];
  for($i=0;$i<101;$i++){$key=$i===100?'former-done':'success'.$i;$keys[]=$key;$done[$key]='saved';$recap=$dailyOnly;$recap['member']=$key;$path=$pubRoot.'/member-'.$key.'.json';file_put_contents($path,json_encode($recap));$hashes[$path]=hash_file('sha256',$path);}
  $errors=array_fill_keys(['former','former2','active-error','missing','old','conflicted'],'Generation failed; retry after checking source availability.');
  $all=array_merge($keys,array_keys($errors));$campaign=['schema'=>4,'members'=>$all,'done'=>$done,'errors'=>$errors,'published'=>false];
  file_put_contents($pubRoot.'/campaign.json',json_encode($campaign));
  // An old but revision-compatible reference must not satisfy the new gate.
  file_put_contents($pubRoot.'/comparison.json',json_encode(Comparison::reference([$dailyOnly])));
  file_put_contents($pubRoot.'/comparison-upgrade.json',json_encode(['identity'=>hash('sha256',json_encode([4,$all,$done],JSON_THROW_ON_ERROR)),'cursor'=>100,'reference'=>['schema'=>4,'revision'=>4,'members'=>999,'axes'=>[]]]));
  $pub->record('success0');$viewsHash=hash_file('sha256',$pubRoot.'/views.json');
  $initialHash=hash_file('sha256',$pubRoot.'/campaign.json');
  $c->exec("UPDATE p2k_tp_members SET current_member=0 WHERE current_member=1");
  $unavailable=false;try{$pub->excludeDeparted($m);}catch(RuntimeException $e){$unavailable=str_contains($e->getMessage(),'roster unavailable');}
  check($unavailable&&hash_file('sha256',$pubRoot.'/campaign.json')===$initialHash,'unavailable roster is not a departure; campaign untouched');
  $c->exec("UPDATE p2k_tp_members SET current_member=1 WHERE username_key IN ('ximoon','active-error')");
  $state=$pub->excludeDeparted($m);
  check($state['excluded_count']===2&&$state['completed']===101&&$state['failed']===4&&$state['remaining']===0&&$state['total']===105&&!$state['published'],'only two failed departures excluded');
  check(array_keys($state['excluded'])===['former','former2']&&$state['excluded']['former']['reason']==='confirmed-departure'&&isset($state['excluded']['former']['previous_error'])&&in_array('former-done',$state['members'],true),'audit evidence retained, completed departed member untouched');
  $blocked=false;try{$pub->publication(true);}catch(RuntimeException $e){$blocked=true;}check($blocked&&!$pub->status()['published'],'genuine errors still block publication');
  $hash=hash_file('sha256',$pubRoot.'/campaign.json');check($pub->excludeDeparted($m)['excluded_count']===2&&hash_file('sha256',$pubRoot.'/campaign.json')===$hash,'repeat exclusion idempotent');
  // Simulate resolving the four genuine errors, retaining their successful data.
  $state=$pub->status();foreach(array_keys($state['errors']) as $key){$recap=$dailyOnly;$recap['member']=$key;file_put_contents($pubRoot.'/member-'.$key.'.json',json_encode($recap));$state['done'][$key]='resolved';unset($state['errors'][$key]);}
  file_put_contents($pubRoot.'/campaign.json',json_encode($state));
  check($pub->status()['comparison_pending']&&$pub->status()['comparison_cursor']===0,'stale same-revision reference and old partial checkpoint rejected after exclusion');
  $blocked=false;try{$pub->publication(true);}catch(InvalidArgumentException $e){$blocked=str_contains($e->getMessage(),'comparison update');}check($blocked,'comparison qualification required before publish');
  $state=$pub->repairComparison();check($state['comparison_pending']&&$state['comparison_cursor']===100,'bounded comparison rebuild');
  $pub=new Store($pubRoot);$state=$pub->repairComparison();check(!$state['comparison_pending']&&$state['completed']===105&&$state['excluded_count']===2,'comparison resumes to adjusted population');
  $ref=json_decode(file_get_contents($pubRoot.'/comparison.json'),true);check($ref['members']===105&&isset($ref['campaign_identity']),'qualified adjusted reference');
  if(gmdate('Y-m-d')>=Metrics::EXCLUSIVE){check($pub->publication(true)['published'],'publication succeeds after true errors resolved and reference qualified');$blocked=false;try{$pub->excludeDeparted($m);}catch(InvalidArgumentException $e){$blocked=true;}check($blocked,'published campaign cannot be altered');}
  foreach($hashes as $path=>$digest)check(hash_file('sha256',$path)===$digest,'successful recap unchanged');
  check(hash_file('sha256',$pubRoot.'/views.json')===$viewsHash,'access history unchanged');
}finally{foreach(glob($pubRoot.'/*')?:[] as $f)unlink($f);if(is_file($pubRoot.'/.htaccess'))unlink($pubRoot.'/.htaccess');rmdir($pubRoot);}
echo "PASS PYR9 explicit departure evidence, audit, genuine error gate, stale reference rejection, bounded rebuild, publication and unchanged saved data\n";
echo "PASS PYR8 grouped radar cohorts, day union, arena counts, independent-reference parity and resumable revision-4 upgrade; PYR7 regression guards\n";
echo "PASS PYR: UTC boundaries, canonical aliases, void exclusion, rank reconstruction, member eligibility, arena precision, named access and checkpoint/publication guards\n";
