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
$admin->exec('CREATE DATABASE ach_b_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_b_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_b_core');$an=db('ach_b_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='ach-b-fixture';$runtime=sys_get_temp_dir().'/p2k-ach-b-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}
$u=member($core,$club,'chronology');$v=member($core,$club,'legacy');$w=member($core,$club,'undated');
function resultMatch(PDO $core,string $club,int $id,int $u,string $start,?string $finish,string $result='win'):void{
    $board=matchBoard($core,$club,$id,$u,'finished',$start);
    sql($core,"UPDATE p2k_tp_match_metadata SET end_time=?,result=?,p2k_score=2,opponent_score=1 WHERE club_slug=? AND match_id=?",[$finish,$result,$club,$id]);
    game($core,$board,1,$start,2);game($core,$board,2,$start,2);
}
for($i=1;$i<=10;$i++){
    $start=sprintf('2025-01-%02d 00:00:00',$i);$end=sprintf('2025-02-%02d 00:00:00',11-$i);
    resultMatch($core,$club,910000+$i,$u,$start,$end);
    resultMatch($core,$club,920000+$i,$v,$start,$end);
}
resultMatch($core,$club,930001,$w,'2025-01-01 00:00:00',null);
sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,'legacy','winning-side-10','2025-02-01 00:00:00','match-result','match','old source','https://www.chess.com/club/matches/920010','2025-03-01 00:00:00','2025-03-01 00:00:00')",[$club]);
$before=awards($an,$club,'legacy');$builder=new AnalyticsBuilder($core,$an);
$report=$builder->previewMatchResultAchievementDates($club,['chronology','legacy','undated']);
must($report['read_only']&&($report['counts']['date_differs']??0)===1,'Report identifies old date and never adjusts it');
must(awards($an,$club,'legacy')===$before&&awards($an,$club,'chronology')===[]&&awards($an,$club,'undated')===[],'Audit does not write');
$builder->refreshAchievementPlayers($club,['chronology','legacy','undated']);
$a=awards($an,$club,'chronology');
must($a['winning-side-10']['earned_at']==='2025-02-10 00:00:00'&&str_ends_with($a['winning-side-10']['source_url'],'910001'),'Production replay tenth finish and correct source');
must($a['photo-finish-5']['earned_at']==='2025-02-05 00:00:00','Fifth close result');
must($a['first-match']['earned_at']==='2025-01-01 00:00:00','Participation remains start-based');
must(awards($an,$club,'legacy')['winning-side-10']===$before['winning-side-10'],'Existing dated award retained byte-for-byte');
$pending=awards($an,$club,'undated')['match-winner-1'];
must($pending['earned_at']===null&&$pending['earned_at_precision']==='threshold-reconciled','Undated finish does not fabricate award date');
sql($core,"UPDATE p2k_tp_match_metadata SET end_time='2025-02-20 00:00:00' WHERE club_slug=? AND match_id=930001",[$club]);
$builder->refreshAchievementPlayers($club,['undated']);
$a=awards($an,$club,'undated')['match-winner-1'];
must($a['earned_at']==='2025-02-20 00:00:00'&&$a['earned_at_precision']==='match-result'&&$a['first_recorded_at']===$pending['first_recorded_at']&&str_ends_with($a['source_url'],'930001'),'Exact date/source fill preserves first record');
$before=awards($an,$club,'undated');$builder->refreshAchievementPlayers($club,['undated']);
must(awards($an,$club,'undated')===$before,'Idempotent exact replay');
echo "PASS ACH-B MariaDB result dates, preserved legacy, read-only audit, missing date repair, participation, idempotence\n";
