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
$admin->exec('CREATE DATABASE ach_f_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_f_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_f_core');$an=db('ach_f_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='promote-to-king';$runtime=sys_get_temp_dir().'/p2k-ach-f-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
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

require_once __DIR__.'/../tools/achievement-meta-uncertainty-diagnostic.php';
seed($an,$club,'active','mca-debut',null,'mca-undated','mca');
seed($an,$club,'active','first-point',null,'threshold-reconciled','match');
seed($an,$club,'active','groups-15','2025-01-01 00:00:00','achievement-threshold');
seed($an,$club,'active','seniority-1m',null,'threshold-reconciled','membership');
seed($an,$club,'active','tournament-first-medal',null,'tournament-pending','tournament');
$archive=$runtime.'/archive.json';file_put_contents($archive,json_encode(['tournaments'=>[['status'=>'finished','finishAt'=>'2025-03-01T10:00:00Z','podium'=>['gold'=>['old-alias']]]]]));
$before=$an->query('SELECT * FROM p2k_an_achievement_unlocks ORDER BY username_key,achievement_key')->fetchAll();
$d=new \P2K\MetaUncertainty\Diagnostic($core,$an,$club,$archive);
$r=$d->batch(['active','former','old-alias','rejoin'],'2027-01-01 00:00:00');
must($r['players']===['active']&&count($r['excluded_noncurrent'])===3,'Canonical current roster only');
$t=$r['details']['active'];
must($t['roots']['mca-debut']['probe']['status']==='insufficient_mca_evidence','Actual empty MCA evidence');
must($t['roots']['first-point']['probe']['status']==='daily_game_exact_candidate','Actual game evidence including canonical aliases');
must($t['roots']['tournament-first-medal']['probe']['at']==='2025-03-01 10:00:00','Alias podium evidence');
must($t['differences']['groups-15']['status']==='not_reconstructed','Retained ownership not reconstructed');
must($before===$an->query('SELECT * FROM p2k_an_achievement_unlocks ORDER BY username_key,achievement_key')->fetchAll(),'All ledger rows unchanged');
$failed=false;
try{$d->read(fn()=>$an->exec("UPDATE p2k_an_achievement_unlocks SET earned_at=NULL"));}catch(PDOException){$failed=true;}
must($failed,'Database enforces read-only transaction');
echo "PASS ACH-F MariaDB: current canonical scope, retained source probes, immutable ledger and read-only transaction enforcement\n";
