<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,CareerProgression,ClubIntelligenceService};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function db(string $name):PDO{return new PDO('mysql:host=127.0.0.1;port='.(getenv('MAD_DB_PORT')?:'3306').';dbname='.$name.';charset=utf8mb4','root',(string)getenv('MAD_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
function schema(PDO $db,string $path):void{foreach(preg_split('/;\s*(?:\r?\n|$)/',file_get_contents($path)) as $sql)if(trim($sql)!=='')$db->exec($sql);}
function sql(PDO $db,string $query,array $params=[]):void{$q=$db->prepare($query);$q->execute($params);}
function awards(PDO $an,string $club,string $user):array{$q=$an->prepare("SELECT * FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key=? ORDER BY achievement_key");$q->execute([$club,$user]);return array_column($q->fetchAll(),null,'achievement_key');}
must(getenv('MAD_DB_PASSWORD')!==false,'Requires disposable MariaDB fixture credentials');
$admin=db('mysql');
$admin->exec('CREATE DATABASE ach_a_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_a_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_a_core');$an=db('ach_a_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='ach-a-fixture';$runtime=sys_get_temp_dir().'/p2k-ach-a-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}
$past=gmdate('Y-m-d H:i:s',time()-172800);$recent=gmdate('Y-m-d H:i:s',time()-86400);$future=gmdate('Y-m-d H:i:s',time()+86400*2);
$a=member($core,$club,'registered-only');$b=member($core,$club,'started');
$bad=matchBoard($core,$club,900001,$a,'registered',$future);game($core,$bad,1,$recent,2);
matchBoard($core,$club,900002,$a,'registered',$past);
matchBoard($core,$club,900003,$a,'in_progress',$future);
matchBoard($core,$club,900004,$a,'in_progress',null);
matchBoard($core,$club,900005,$a,'unknown',$past);
matchBoard($core,$club,900006,$a,'in_progress',$past,1);
for($i=0;$i<9;$i++){
    $board=matchBoard($core,$club,900010+$i,$b,'in_progress',$past);
    if($i===0){game($core,$board,1,$recent,2);game($core,$board,2,$future,2);}
    if($i===1){game($core,$board,1,gmdate('Y-m-d H:i:s',time()-259200),2);}
}
matchBoard($core,$club,900019,$b,'registered',$future);
$legacy=member($core,$club,'legacy');matchBoard($core,$club,900020,$legacy,'registered',$past);
sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_url,first_recorded_at,last_verified_at) VALUES(?,'legacy','first-match',?,'match-time','match','https://www.chess.com/club/matches/900020',?,?)",[$club,$past,$recent,$recent]);
$legacyBefore=awards($an,$club,'legacy');
$builder=new AnalyticsBuilder($core,$an);
$builder->refreshAchievementPlayers($club,['registered-only','started','legacy']);
must(awards($an,$club,'registered-only')===[],'Unconfirmed rows cannot grant direct or meta awards');
must(awards($an,$club,'legacy')===$legacyBefore,'Retained prospective source stays unchanged; does not drive meta');
$s=awards($an,$club,'started');
foreach(['first-match','league-debut','1wl-competitor','large-match-200','first-point','1wl-first-point','breadth-groups-1'] as $k)must(isset($s[$k]),'Valid actual participation: '.$k);
foreach(['matches-10','league-regular','1wl-veteran','chess960-matches-10','match-score-15','match-score-20'] as $k)must(!isset($s[$k]),'No premature grant: '.$k);
$t=CareerProgression::dailyAchievementTotals($core,$club,['started']);
must((int)$t['matches']===9&&(int)$t['games']===1&&(float)$t['points']===1.0&&(int)$t['wins']===1,'Fallback totals exclude registration, future game and pre-start game');
$t=CareerProgression::dailyAchievementTotals($core,$club,['registered-only']);
must((int)$t['matches']===0&&(int)$t['games']===0,'Fallback cannot award first match/point for registration');
$profile=(new ClubIntelligenceService($core,$an,$club))->memberProfile('started')['member'];
$progress=array_column($profile['achievement_progress'],null,'key');
must((int)$progress['matches-10']['current']===9&&(int)$progress['league-regular']['current']===9,'Player progress matches eligible replay');
sql($core,"UPDATE p2k_tp_match_metadata SET status='in_progress',start_time=? WHERE club_slug=? AND match_id=900019",[$recent,$club]);
$builder->refreshAchievementPlayers($club,['started']);
$s2=awards($an,$club,'started');
foreach(['matches-10','league-regular','1wl-veteran','chess960-matches-10'] as $k)must($s2[$k]['earned_at']===$recent,'Unlock at confirmed start: '.$k);
foreach($s as $k=>$row)must($s2[$k]===$row,'Previously valid exact row unchanged: '.$k);
$builder->refreshAchievementPlayers($club,['started']);must(awards($an,$club,'started')===$s2,'Idempotent replay');
echo "PASS ACH-A MariaDB: registered (past/future), unknown, void, missing/future start, future and pre-start games, actual start, fallback/progress, retained evidence, meta and idempotence\n";
