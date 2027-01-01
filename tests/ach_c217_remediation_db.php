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
$admin->exec('CREATE DATABASE ach_c_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_c_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_c_core');$an=db('ach_c_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='ach-c-fixture';$runtime=sys_get_temp_dir().'/p2k-ach-c-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}
require_once $root.'/tools/achievement-match-result-remediation.php';
use P2K\AchievementRepair\Repair;
use function P2K\AchievementRepair\{same,encoded,decodeFile};
function one(PDO $db,string $club,string $u,string $key):?array{return awards($db,$club,$u)[$key]??null;}
function fixtureMatch(PDO $core,string $club,int $id,int $u,string $start,string $finish,string $result='win'):void{
    $board=matchBoard($core,$club,$id,$u,'finished',$start);
    sql($core,"UPDATE p2k_tp_match_metadata SET end_time=?,result=?,p2k_score=?,opponent_score=? WHERE club_slug=? AND match_id=?",[$finish,$result,$result==='win'?2:0,$result==='win'?1:2,$club,$id]);
    game($core,$board,1,$finish,$result==='win'?2:0);game($core,$board,2,$finish,$result==='win'?2:0);
}
function fails(callable $fn,string $message):void{
    try{$fn();}catch(Throwable $e){return;}
    throw new RuntimeException($message);
}
function setRow(PDO $db,array $row):void{
    sql($db,"UPDATE p2k_an_achievement_unlocks SET earned_at=?,earned_at_precision=?,source_type=?,source_name=?,source_url=?,first_recorded_at=?,last_verified_at=? WHERE club_slug=? AND username_key=? AND achievement_key=?",array_map(static fn($k)=>$row[$k],['earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at','club_slug','username_key','achievement_key']));
}
$users=[];$builder=new AnalyticsBuilder($core,$an);
for($i=1;$i<=25;$i++){
    $name=sprintf('player-%02d',$i);$users[]=$name;
    fixtureMatch($core,$club,950000+$i,member($core,$club,$name),'2025-01-01 00:00:00','2025-03-01 00:00:00');
}
$rival=member($core,$club,'rival');
fixtureMatch($core,$club,960001,$rival,'2025-01-01 00:00:00','2025-02-01 00:00:00','loss');
fixtureMatch($core,$club,960002,$rival,'2025-01-02 00:00:00','2025-03-01 00:00:00');
$users[]='rival';$users[]='retired';sort($users,SORT_STRING);
foreach(array_chunk($users,20) as $group)$builder->refreshAchievementPlayers($club,$group);
must(one($an,$club,'rival','rivalry-turnaround')!==null,'Fixture must have rival award');
sql($an,"DELETE FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key='rival' AND achievement_key='rivalry-turnaround'",[$club]);
sql($an,"UPDATE p2k_an_achievement_unlocks SET earned_at='2025-02-01 00:00:00',earned_at_precision='match-time',source_name='legacy source',source_url='https://www.chess.com/club/matches/999' WHERE club_slug=? AND username_key LIKE 'player-%' AND achievement_key='match-winner-1'",[$club]);
sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,'retired','match-saver-1','2025-01-01 00:00:00','match-result','match','legacy','https://www.chess.com/club/matches/888','2025-06-01 00:00:00','2025-06-01 00:00:00')",[$club]);
$retired=one($an,$club,'retired','match-saver-1');$unrelated=one($an,$club,'player-01','first-match');
$dir=$runtime.'/audit';mkdir($dir,0700);$counts=[];$chunks=array_chunk($users,20);
foreach($chunks as $i=>$group){
    $p=$builder->previewMatchResultAchievementDates($club,$group);$p['club_slug']=$club;$p['has_more']=$i<count($chunks)-1;$p['next_after']=$p['has_more']?end($group):null;
    file_put_contents($dir.'/page-'.sprintf('%06d',$i+1).'.json',encoded($p));
    foreach($p['counts'] as $k=>$v)$counts[$k]=($counts[$k]??0)+$v;
}
must(($counts['date_differs']??0)===25&&($counts['missing_award']??0)===1&&($counts['not_reconstructed']??0)===1,'Expected audit scope');
$summary=['release'=>P2K\AchievementRepair\RELEASE,'read_only'=>true,'scope_complete'=>true,'batches'=>count($chunks),'players_checked'=>count($users),'achievements_checked'=>array_sum($counts),'counts'=>$counts];
file_put_contents($dir.'/summary.json',encoded($summary));
$work=$runtime.'/repair';$repair=new Repair($core,$an,$club,$work);
$bad=$summary;$bad['players_checked']++;file_put_contents($dir.'/summary.json',encoded($bad));
fails(fn()=>$repair->audit($dir),'Corrupt audit summary must fail');file_put_contents($dir.'/summary.json',encoded($summary));
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='changed after audit' WHERE club_slug=? AND username_key='player-02' AND achievement_key='match-winner-1'",[$club]);
$before=one($an,$club,'player-01','match-winner-1');$plan=$repair->dryRun($dir);
must($plan['read_only']&&$plan['counts']['planned_date']===24&&$plan['counts']['planned_grant']===1&&$plan['counts']['ledger_changed']===1,'Dry-run filters stale ledger');
must(same($before,one($an,$club,'player-01','match-winner-1'))&&one($an,$club,'rival','rivalry-turnaround')===null,'Dry-run must not mutate rows');
must($repair->dryRun($dir)===$plan,'Plan immutable and repeatable');
fails(fn()=>$repair->apply('incorrect'),'Wrong confirmation rejected');
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='changed after plan' WHERE club_slug=? AND username_key='player-03' AND achievement_key='match-winner-1'",[$club]);
sql($core,"UPDATE p2k_tp_match_metadata SET end_time='2025-03-02 00:00:00' WHERE club_slug=? AND match_id=950004",[$club]);
$conv=one($an,$club,'player-05','match-winner-1');$conv['earned_at']='2025-03-01 00:00:00';$conv['earned_at_precision']='match-result';$conv['source_name']='1WL fixture 950005';$conv['source_url']='https://www.chess.com/club/matches/950005';setRow($an,$conv);
$first=$repair->apply($plan['apply_confirmation'],1);
must(!$first['complete']&&$first['batches_done']===1&&$first['counts']['ledger_changed']===1&&$first['counts']['replay_changed']===1&&$first['counts']['already_converged']===1,'One bounded batch, fresh drift detected');
$a=one($an,$club,'player-01','match-winner-1');
must($a['earned_at']==='2025-03-01 00:00:00'&&$a['earned_at_precision']==='match-result'&&$a['source_url']==='https://www.chess.com/club/matches/950001'&&$a['first_recorded_at']===$before['first_recorded_at'],'Corrected date/source and preserved discovery');
must(same($retired,one($an,$club,'retired','match-saver-1'))&&same($unrelated,one($an,$club,'player-01','first-match')),'Unreconstructed and unrelated records untouched');
$journal=decodeFile($work.'/batch-0001.json');
// Simulate commit succeeded but completion marker was not recorded.
unlink($work.'/batch-0001.applied.json');
$recovered=$repair->apply($plan['apply_confirmation'],1);
must(!$recovered['complete']&&same($a,one($an,$club,'player-01','match-winner-1')),'Interrupted postcommit replay is idempotent');
// Simulate journal persisted and transaction rolled back before commit.
foreach($journal['operations'] as $op){must($op['before']!==null,'Expected date updates only in first batch');setRow($an,$op['before']);}
unlink($work.'/batch-0001.applied.json');
$recovered=$repair->apply($plan['apply_confirmation'],1);
must(!$recovered['complete']&&same($a,one($an,$club,'player-01','match-winner-1')),'Interrupted precommit replay resumes with exact preimages');
$done=$repair->apply($plan['apply_confirmation']);
must($done['complete']&&$done['counts']['corrected']===21&&$done['counts']['granted']===1,'Final planned correction and grant totals');
must(one($an,$club,'rival','rivalry-turnaround')['earned_at']==='2025-03-01 00:00:00','Missing rivalry award granted');
must($repair->apply($plan['apply_confirmation'])===$done,'Apply repeat is idempotent');
$second=decodeFile($work.'/batch-0002.json');
$conflict=one($an,$club,'player-25','match-winner-1');$drift=$conflict;$drift['source_name']='external change';setRow($an,$drift);
fails(fn()=>$repair->rollback($done['rollback_confirmation']),'Rollback conflict must fail closed');
must(same($drift,one($an,$club,'player-25','match-winner-1'))&&one($an,$club,'rival','rivalry-turnaround')!==null,'No partial writes in conflicting rollback batch');
setRow($an,$conflict);
$rolled=$repair->rollback($done['rollback_confirmation']);
must($rolled['complete']&&$rolled['counts']['original_rows_restored']===21&&$rolled['counts']['insertions_reverted']===1,'Whole campaign rollback');
foreach([$journal,$second] as $j)foreach($j['operations'] as $op){$a=$op['after'];must(same(one($an,$club,$a['username_key'],$a['achievement_key']),$op['before']),'Exact rollback row');}
must(same($conv,one($an,$club,'player-05','match-winner-1'))&&same($retired,one($an,$club,'retired','match-saver-1')),'Already converged and unsupported untouched by rollback');
must($repair->rollback($done['rollback_confirmation'])===$rolled,'Rollback repeat is idempotent');
fails(fn()=>$repair->apply($plan['apply_confirmation']),'Apply after rollback forbidden');
echo "PASS ACH-C MariaDB: complete audit validation, dry-run, checksum gate, bounded updates and grants, ledger/source drift, unchanged and unsupported protection, pre/postcommit resume, conflict-safe exact rollback, idempotence\n";
