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
$admin->exec('CREATE DATABASE ach_g_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_g_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_g_core');$an=db('ach_g_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='promote-to-king';$runtime=sys_get_temp_dir().'/p2k-ach-g-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}


require_once __DIR__.'/../tools/achievement-concurrent-chronology-audit.php';
use P2K\TeamPoints\CareerProgression as C;
use P2K\ConcurrentChronologyAudit\Audit;
$active=member($core,$club,'active');$alias=member($core,$club,'old-alias');$fresh=member($core,$club,'fresh');$former=member($core,$club,'former');$possible=member($core,$club,'possible');
sql($core,"UPDATE p2k_tp_members SET current_member=0 WHERE club_slug=? AND username_key IN ('former','old-alias')",[$club]);
sql($core,"INSERT INTO p2k_miac_canonical_map(club_slug,username_key,canonical_username_key,canonical_username,resolution_reason,identity_map_generation,conflict,updated_at) VALUES(?,'old-alias','active','active','admin_confirmed',1,0,'2020-01-01')",[$club]);
$base=990000;
foreach([[$active,$active,$alias],[$fresh,$fresh,$fresh],[$former,$former,$former],[$possible,$possible,$possible]] as $i=>$who){
    foreach($who as $j=>$id){
        $mid=$base+$i*10+$j;$start=sprintf('2025-01-%02d 00:00:00',$j+1);
        $board=matchBoard($core,$club,$mid,$id,$i===3?'in_progress':'finished',$start);
        if($i!==3){
            sql($core,"UPDATE p2k_tp_match_metadata SET end_time='2025-01-20 00:00:00',result='win',p2k_score=2,opponent_score=1 WHERE club_slug=? AND match_id=?",[$club,$mid]);
            game($core,$board,1,'2025-01-10 00:00:00',2);game($core,$board,2,'2025-01-11 00:00:00',0);
            sql($core,"UPDATE p2k_tp_boards SET finished_game_count=2,state='complete_immutable' WHERE board_id=?",[$board]);
        }
    }
}
matchBoard($core,$club,990099,$active,'registered','2025-01-01 00:00:00');
foreach(['active','former'] as $u)sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,?,'concurrent-games-5','2025-01-02 00:00:00','reconstructed-game-inter','match','legacy','https://www.chess.com/club/matches/990001','2026-01-01','2026-01-01')",[$club,$u]);
$before=awards($an,$club,'active');$formerBefore=awards($an,$club,'former');
$an->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
$d=new Audit($core,$an,$club);$r=$d->batch(['active','fresh','former','old-alias','possible'],'2027-01-01 00:00:00');
must($r['players']===['active','fresh','possible']&&$r['excluded_noncurrent']===['former','old-alias'],'Current canonical roster only');
$t=$r['details']['active'];
must($t['base']['concurrent-games-5']['status']==='candidate_date_later'&&$t['base']['concurrent-games-5']['candidate']['earned_at']==='2025-01-03 00:00:00','Independent actual query includes historical alias, no registration');
must($r['details']['fresh']['base']['concurrent-games-5']['status']==='missing_exact_award'&&$r['details']['possible']['base']['concurrent-games-5']['status']==='missing_possible_only_award','Missing exact vs possible-only separated');
must(awards($an,$club,'active')===$before&&awards($an,$club,'former')===$formerBefore&&awards($an,$club,'fresh')===[],'Read-only source simulation writes nothing');
$builder=new AnalyticsBuilder($core,$an);$builder->refreshAchievementPlayers($club,['active','fresh','former','possible']);
$a=awards($an,$club,'active');$f=awards($an,$club,'fresh');$p=awards($an,$club,'possible');
must($a['concurrent-games-5']===$before['concurrent-games-5']&&awards($an,$club,'former')===$formerBefore,'Runtime does not rewrite previous concurrent or former awards');
must($f['concurrent-games-5']['earned_at_precision']===C::CONCURRENT_PRECISION&&$f['concurrent-games-5']['earned_at']==='2025-01-03 00:00:00','Strict SQL persists compact verified precision');
must(!isset($p['concurrent-games-5']),'Possible-only current in-progress source does not grant');
$profile=(new ClubIntelligenceService($core,$an,$club))->memberProfile('possible');
must($profile['member']['achievement_metrics']['concurrent_games_peak']===0,'Profile progress uses same lower envelope');
$builder->refreshAchievementPlayers($club,['active','fresh','possible']);must(awards($an,$club,'fresh')['concurrent-games-5']===$f['concurrent-games-5'],'New exact record idempotent');
$failed=false;try{$d->read(fn()=>$an->exec("UPDATE p2k_an_achievement_unlocks SET earned_at=NULL"));}catch(PDOException){$failed=true;}must($failed,'Database enforces read-only audit');
echo "PASS ACH-G actual MariaDB: canonical roster/alias, blocked former, strict compact precision, legacy immutable, current profile parity, read-only simulation and idempotence\n";
