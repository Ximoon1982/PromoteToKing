<?php
declare(strict_types=1);
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,CareerProgression,ClubIntelligenceService,Repository,AnalyticsRefreshRuntime};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function db(string $name):PDO{return new PDO('mysql:host=127.0.0.1;port='.(getenv('MAD_DB_PORT')?:'3306').';dbname='.$name.';charset=utf8mb4','root',(string)getenv('MAD_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
function schema(PDO $db,string $path):void{foreach(preg_split('/;\s*(?:\r?\n|$)/',file_get_contents($path)) as $sql)if(trim($sql)!=='')$db->exec($sql);}
function sql(PDO $db,string $query,array $params=[]):void{$q=$db->prepare($query);$q->execute($params);}
function awards(PDO $an,string $club,string $user):array{$q=$an->prepare("SELECT * FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key=? ORDER BY achievement_key");$q->execute([$club,$user]);return array_column($q->fetchAll(),null,'achievement_key');}
must(getenv('MAD_DB_PASSWORD')!==false,'Requires disposable MariaDB fixture credentials');
$admin=db('mysql');
$admin->exec('CREATE DATABASE ach_d_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_d_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_d_core');$an=db('ach_d_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='promote-to-king';$runtime=sys_get_temp_dir().'/p2k-ach-d-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}

$active=member($core,$club,'active');$former=member($core,$club,'former');$alias=member($core,$club,'old-alias');$rejoin=member($core,$club,'rejoin');
sql($core,"UPDATE p2k_tp_members SET current_member=0 WHERE club_slug=? AND username_key IN ('former','old-alias','rejoin')",[$club]);
sql($core,"INSERT INTO p2k_miac_canonical_map(club_slug,username_key,canonical_username_key,canonical_username,resolution_reason,identity_map_generation,conflict,updated_at) VALUES(?,'old-alias','active','active','admin_confirmed',1,0,'2020-01-01')",[$club]);
foreach([[$active,970001],[$former,970002],[$alias,970003],[$rejoin,970004]] as [$id,$match]){
    $b=matchBoard($core,$club,$match,$id,'finished','2025-01-01 00:00:00');
    sql($core,"UPDATE p2k_tp_match_metadata SET end_time='2025-02-01 00:00:00',result='win',p2k_score=2,opponent_score=1 WHERE club_slug=? AND match_id=?",[$club,$match]);
    game($core,$b,1,'2025-01-02 00:00:00',2);
}
function seed(PDO $an,string $club,string $user,string $key,?string $at,string $p='match-time',?string $source=null):void{
    sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,first_recorded_at,last_verified_at) VALUES(?,?,?,?,?,?,'2026-01-01','2026-01-01')",[$club,$user,$key,$at,$p,$source]);
}
seed($an,$club,'former','first-match','2025-01-01 00:00:00');
seed($an,$club,'former','groups-1','2025-01-01 00:00:00');
seed($an,$club,'former','tournament-first-medal','2025-01-01 00:00:00','tournament-period','tournament');
seed($an,$club,'active','first-match','2025-01-01 00:00:00');
seed($an,$club,'active','breadth-groups-1','2025-12-01 00:00:00','achievement-threshold');
foreach(['active'=>0,'former'=>1,'rejoin'=>0] as $u=>$stale)sql($an,"INSERT INTO p2k_an_player_totals(club_slug,username_key,username,current_member,points,matches,games,wins,updated_at) VALUES(?,?,?,?,100,50,100,50,UTC_TIMESTAMP())",[$club,$u,$u,$stale]);
$before=awards($an,$club,'former');
must(CareerProgression::currentAchievementUsers($core,$club)===['active'],'Current canonical roster only; historical alias is not a separate member');
$repository=new Repository($core,$an);$catalog=array_column($repository->publicAchievementCatalog($club),null,'key');$first=$catalog['first-match'];
must($first['earned_member_count']===2&&$first['earned_current_member_count']===1&&$first['club_current_member_count']===1,'Ownership numerator and denominator use Core even with stale inverse projection');
$profile=$repository->publicPlayerProfile($club,'former','modal');
must(array_keys(array_column($profile['achievements'],null,'key'))===['first-match','tournament-first-medal'],'Former profile exposes stored known catalogue awards only, no dynamically earned fallback');
must((new ClubIntelligenceService($core,$an,$club))->memberProfile('former')['found']===false,'Former member has no current progress');
$builder=new AnalyticsBuilder($core,$an);
$audit=$builder->previewMetaAchievementDates($club,['active','former','rejoin']);
must($audit['players']===['active']&&$audit['excluded_noncurrent']===['former','rejoin'],'Meta audit current only');
must(($audit['counts']['date_differs']??0)===1,'Read-only meta audit finds wrong legacy date');
$builder->refreshAchievementPlayers($club,['former','rejoin']);
must(awards($an,$club,'former')===$before&&awards($an,$club,'rejoin')===[],'All-ineligible target cannot become a full refresh or touch former cleanup');
must(count(awards($an,$club,'active'))===2,'No unbounded rebuild');
$builder->refreshAchievementPlayers($club,['active','former']);
$activeRows=awards($an,$club,'active');
must(isset($activeRows['first-point'],$activeRows['match-winner-1'])&&$activeRows['breadth-groups-1']['earned_at']==='2025-12-01 00:00:00','Current member gets awards; existing dated meta record unchanged');
must(awards($an,$club,'old-alias')===[]&&awards($an,$club,'former')===$before,'Historical alias evidence may contribute only to current canonical identity; former ledger frozen');
$builder->refreshAchievementsIfNeeded($club);
must(awards($an,$club,'former')===$before&&awards($an,$club,'rejoin')===[],'Full entry also excludes former members');
[$marker,$lock]=AnalyticsRefreshRuntime::paths($club,'achievements');$queuePath=preg_replace('/\.json$/D','-queue.json',$marker);
$watermark=$builder->achievementSourceWatermark($club);
file_put_contents($marker,json_encode(['completed_epoch'=>time()-1801,'result'=>['mca_repair_revision'=>1,'seniority_repair_revision'=>1],'achievement_current_members'=>['active']]));
file_put_contents($queuePath,json_encode(['watermark'=>$watermark,'targets'=>['active','former'],'cursor'=>0,'current_members'=>['active'],'mca_repair_revision'=>1,'seniority_repair_revision'=>1]));
sql($core,"UPDATE p2k_tp_members SET current_member=0 WHERE club_slug=? AND username_key='active'",[$club]);
$r=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($r['refreshed'])&&$r['processed']===0&&awards($an,$club,'active')===$activeRows&&awards($an,$club,'former')===$before,'Resumed queue drops players who departed; no record mutation');
$c=array_column($repository->publicAchievementCatalog($club),null,'key')['first-match'];
must($c['earned_current_member_count']===0&&$c['club_current_member_count']===0,'Empty roster is zero, not all history');
sql($core,"UPDATE p2k_tp_members SET current_member=1 WHERE club_slug=? AND username_key='rejoin'",[$club]);
$m=json_decode(file_get_contents($marker),true);$m['completed_epoch']=time()-1801;file_put_contents($marker,json_encode($m));
$r=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($r['refreshed'])&&isset(awards($an,$club,'rejoin')['first-match']),'Rejoin catches up despite no new game or changed join timestamp');
must(awards($an,$club,'former')===$before,'Former history remains byte-for-byte unchanged');
echo "PASS ACH-D MariaDB: authoritative ownership with stale projection, former profiles frozen, empty targets and roster, queued departure, rejoin, read-only audit and stored dates protected\n";
