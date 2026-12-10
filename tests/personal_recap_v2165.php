<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points/src/bootstrap.php';
require_once __DIR__.'/../server/shared/FilesystemCache.php';
use P2K\TeamPoints\PersonalRecap\{Metrics,Store};
function check(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$c=new PDO('sqlite::memory:');$a=new PDO('sqlite::memory:');foreach([$c,$a] as $db)$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$c->exec("CREATE TABLE p2k_tp_members(club_slug TEXT,username_key TEXT,username TEXT,avatar_url TEXT,current_member INT);
INSERT INTO p2k_tp_members VALUES('p2k','ximoon','ximoon',NULL,1),('p2k','former','former',NULL,0);
CREATE TABLE p2k_miac_canonical_map(club_slug TEXT,username_key TEXT,canonical_username_key TEXT,conflict INT);
INSERT INTO p2k_miac_canonical_map VALUES('p2k','ximoon','ximoon',0),('p2k','old','ximoon',0);
CREATE TABLE p2k_tp_match_metadata(club_slug TEXT,match_id INT,match_name TEXT,opponent_slug TEXT,opponent_name TEXT,is_league INT,rules TEXT,board_count INT,end_time TEXT,result TEXT,is_void INT,status TEXT,start_time TEXT);
INSERT INTO p2k_tp_match_metadata VALUES('p2k',1,'TCMAC R1','opponent','Opponent',1,'chess',42,'2026-12-10 21:00:00','loss',0,'finished','2026-01-02 00:00:00'),('p2k',2,'Void','other','Other',0,'chess',9,NULL,'unknown',1,'in_progress','2026-01-02 00:00:00');
CREATE TABLE p2k_tp_point_events(club_slug TEXT,username_key TEXT,game_url TEXT,game_end_utc TEXT,points REAL,match_id INT,board_url TEXT);
INSERT INTO p2k_tp_point_events VALUES
('p2k','old','prior','2025-12-31 23:59:59',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','old','start','2026-01-01 00:00:00',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','end','2026-12-10 23:59:59',0.5,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','next','2026-12-11 00:00:00',1,1,'https://api.chess.com/pub/match/1/1'),
('p2k','ximoon','void','2026-06-01 00:00:00',1,2,'https://api.chess.com/pub/match/2/1');
CREATE TABLE p2k_tp_participations(club_slug TEXT,username_key TEXT,match_id INT);
INSERT INTO p2k_tp_participations VALUES('p2k','ximoon',1),('p2k','old',1),('p2k','ximoon',2);
CREATE TABLE p2k_g_match_players(match_id INT,board_no INT,username_key TEXT,is_p2k INT);
INSERT INTO p2k_g_match_players VALUES(1,1,'opponentplayer',0);");
$a->exec("CREATE TABLE p2k_lr_attributions(club_slug TEXT,file_id INT,source_row_no INT,canonical_username_key TEXT,conflict INT);
CREATE TABLE p2k_lr_source_rows(club_slug TEXT,file_id INT,source_row_no INT,score REAL,games INT,wins INT,draws INT,losses INT,rank_value INT);
CREATE TABLE p2k_lr_files(club_slug TEXT,id INT,status TEXT,effective_event_date TEXT,event_date_precision TEXT);
INSERT INTO p2k_lr_files VALUES('p2k',1,'processed','2025-12-31','known'),('p2k',2,'processed','2026-12-10','known'),('p2k',3,'processed','2026-12-11','known'),('p2k',4,'processed','2026-11-30','upload-fallback');
INSERT INTO p2k_lr_attributions VALUES('p2k',1,1,'ximoon',0),('p2k',2,1,'ximoon',0),('p2k',3,1,'ximoon',0),('p2k',4,1,'ximoon',0);
INSERT INTO p2k_lr_source_rows VALUES('p2k',1,1,45,5,3,1,1,4),('p2k',2,1,15,7,5,1,1,2),('p2k',3,1,70,7,5,1,1,1),('p2k',4,1,20,NULL,NULL,NULL,NULL,3);");
$m=new Metrics($c,$a,'p2k');$d=$m->compute('XIMOON');
check($d['daily']['points']===1.5&&$d['daily']['games']===2,'UTC boundary/alias/void');
check($d['daily']['rank_start']['points']===1.0&&$d['daily']['rank_end']['points']===2.5,'rank balance');
check($d['daily']['matches']===1&&$d['daily']['matches_started']===1&&$d['daily']['team_losses']===1,'distinct participation and loss');
check($d['daily']['unique_opponents']===1&&$d['daily']['league_matches']===1,'opponents and league');
check($d['arena']['points']===15.0&&$d['arena']['rank_start']['points']===45.0&&$d['arena']['rank_end']['name']==='Live Pawn','arena cutoff and rank');
check($d['arena']['approximate_excluded']===1&&$d['arena']['results_covered']===1,'coverage');
check($m->member('former')===null&&count($m->members())===1,'membership');
try{Metrics::key('../outside');throw new RuntimeException('accepted path traversal');}catch(InvalidArgumentException){}
$root=sys_get_temp_dir().'/pyr-'.bin2hex(random_bytes(6));$store=new Store($root);
try{
  $store->record('ximoon');$store->record('XIMOON');check($store->views()['ximoon']['views']===2,'named access');
  if(gmdate('Y-m-d')>=Metrics::EXCLUSIVE){
    $s=$store->start($m->members());check($s['remaining']===1&&!$s['published'],'campaign');
    $s=$store->step($m,'ximoon');check($s['completed']===1&&$s['remaining']===0,'checkpoint');
    $store=new Store($root);check($store->get('ximoon')['daily']['games']===2&&$store->status()['completed']===1,'resume persisted');
    check($store->publication(true)['published']===true,'publication gate');
    $store->publication(false);
  }else{try{$store->start($m->members());throw new RuntimeException('early campaign accepted');}catch(RuntimeException $e){check(str_contains($e->getMessage(),'cutoff'),'cutoff gate');}}
}finally{foreach(glob($root.'/*')?:[] as $f)unlink($f);if(is_file($root.'/.htaccess'))unlink($root.'/.htaccess');rmdir($root);}
echo "PASS PYR: UTC boundaries, canonical aliases, void exclusion, rank reconstruction, member eligibility, arena precision, named access and checkpoint/publication guards\n";
