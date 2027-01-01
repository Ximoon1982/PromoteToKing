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
$admin->exec('CREATE DATABASE ach_e_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_e_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_e_core');$an=db('ach_e_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='promote-to-king';$runtime=sys_get_temp_dir().'/p2k-ach-e-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}

require_once $root.'/tools/achievement-meta-date-remediation.php';
use P2K\MetaAchievementRepair\Repair;
use P2K\TeamPoints\AchievementCatalog;
use function P2K\MetaAchievementRepair\{same,encoded,decodeFile,proof};
function one(PDO $db,string $club,string $u,string $key='breadth-groups-1'):?array{return awards($db,$club,$u)[$key]??null;}
function fails(callable $fn,string $message):void{
    try{$fn();}catch(Throwable $e){return;}
    throw new RuntimeException($message);
}
function seed(PDO $db,string $club,string $u,string $key,?string $at,string $p='game-time',?string $source=null):void{
    sql($db,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,?,?,?,?,?,?,?,'2026-01-01','2026-01-01')",[$club,$u,$key,$at,$p,$source,$source?'source retained':null,$source?'https://www.chess.com/club/matches/42':'']);
}
function setRow(PDO $db,array $row):void{
    sql($db,"UPDATE p2k_an_achievement_unlocks SET earned_at=?,earned_at_precision=?,source_type=?,source_name=?,source_url=?,first_recorded_at=?,last_verified_at=? WHERE club_slug=? AND username_key=? AND achievement_key=?",array_map(static fn($k)=>$row[$k],['earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at','club_slug','username_key','achievement_key']));
}
function leave(PDO $db,string $club,string $u):void{sql($db,"UPDATE p2k_tp_members SET current_member=0 WHERE club_slug=? AND username_key=?",[$club,$u]);}
$users=[];$builder=new AnalyticsBuilder($core,$an);
for($i=1;$i<=25;$i++){
    $u=sprintf('player-%02d',$i);$users[]=$u;member($core,$club,$u);
    seed($an,$club,$u,'first-match','2025-01-01 03:00:00','match-time','match');
    seed($an,$club,$u,'breadth-groups-1','2025-11-01 00:00:00','achievement-threshold','derived');
}
foreach(['day','day-precision','collector','collector-day','uncertain','unreconstructed','missing','missing-date','retired'] as $u){member($core,$club,$u);if($u!=='retired')$users[]=$u;}
foreach(['day','day-precision'] as $u){
    seed($an,$club,$u,'mca-debut','2025-02-01 12:00:00','mca-event-date');
    seed($an,$club,$u,'breadth-groups-1',$u==='day'?'2025-11-01 00:00:00':'2025-02-01 12:00:00','achievement-threshold');
}
$keys=[];
foreach(AchievementCatalog::all() as $item){if(in_array($item['key'],CareerProgression::metaAchievementKeys(),true))continue;$keys[]=$item['key'];if(count($keys)===24)break;}
foreach(['collector','collector-day'] as $u){
    foreach(array_slice($keys,0,$u==='collector'?24:23) as $i=>$key)seed($an,$club,$u,$key,sprintf('2025-03-%02d 00:00:00',$i+1));
    if($u==='collector-day')seed($an,$club,$u,'mca-debut','2025-03-24 12:00:00','mca-event-date');
    seed($an,$club,$u,'breadth-groups-1','2025-03-01 00:00:00','achievement-threshold');
    seed($an,$club,$u,'collector-25','2025-11-01 00:00:00','achievement-count-thresh','derived');
}
foreach(['uncertain','missing','missing-date','retired'] as $u)seed($an,$club,$u,'first-match','2025-01-01 03:00:00','match-time');
seed($an,$club,'uncertain','mca-debut',null,'mca-undated');seed($an,$club,'uncertain','breadth-groups-1','2025-11-01 00:00:00','achievement-threshold');
seed($an,$club,'unreconstructed','groups-all','2025-11-01 00:00:00','achievement-threshold');
seed($an,$club,'missing-date','breadth-groups-1',null,'threshold-reconciled');
seed($an,$club,'retired','breadth-groups-1','2025-11-01 00:00:00','achievement-threshold');leave($core,$club,'retired');
$protected=[];foreach(['uncertain','unreconstructed','missing','missing-date','retired'] as $u)$protected[$u]=awards($an,$club,$u);
sort($users,SORT_STRING);$chunks=array_chunk($users,20);$counts=[];$diff=[];$by=[];$start=gmdate('Y-m-d H:i:s');
foreach($chunks as $group){
    $p=$builder->previewMetaAchievementDates($club,$group);must($p['excluded_noncurrent']===[],'Audit roster unchanged');
    foreach($p['counts'] as $k=>$v)$counts[$k]=($counts[$k]??0)+$v;
    foreach($p['differences'] as $d){$diff[]=$d;$k=$d['achievement_key'];$st=$d['status'];$by[$k][$st]=($by[$k][$st]??0)+1;}
}
must($counts['date_differs']===28&&$counts['precision_differs']===1&&$counts['date_uncertain']===1&&$counts['not_reconstructed']===1&&$counts['missing_date']===1&&$counts['missing_award']>=1,'Expected actual ACH-D replay categories: '.json_encode($counts));
$report=['read_only'=>true,'scope_complete'=>true,'scope'=>'initial_current_roster','started_utc'=>$start,'completed_utc'=>gmdate('Y-m-d H:i:s'),'club_slug'=>$club,'initial_current_members'=>count($users),'players_checked'=>count($users),'batches'=>count($chunks),'achievements_checked'=>array_sum($counts),'counts'=>$counts,'by_achievement'=>$by,'excluded_noncurrent'=>[],'joined_during_audit'=>[],'left_during_audit'=>[],'differences'=>$diff];
$audit=$runtime.'/audit.json';file_put_contents($audit,encoded($report));
$repair=new Repair($core,$an,$club,$runtime.'/repair');$work=$runtime.'/repair';
must(proof('breadth-groups-1',['at'=>'2025-02-01 12:00:00','precision'=>'achievement-threshold','earliest'=>'2025-02-01 00:00:00','latest'=>'2025-02-01 23:59:59'])===null,'Day range must not be claimed as exact');
must(proof('collector-25',['at'=>'2025-02-01 12:00:00','precision'=>'breadth-threshold-day','earliest'=>'2025-02-01 00:00:00','latest'=>'2025-02-01 23:59:59'])===null,'Wrong family precision rejected');
$bad=$report;$bad['counts']['date_differs']++;$bad['achievements_checked']++;file_put_contents($audit,encoded($bad));
fails(fn()=>$repair->audit($audit),'Status count mismatch rejected');
$bad=$report;$bad['by_achievement']['breadth-groups-1']['date_differs']++;file_put_contents($audit,encoded($bad));
fails(fn()=>$repair->audit($audit),'Per-achievement mismatch rejected');
$bad=$report;$bad['left_during_audit']=['retired'];file_put_contents($audit,encoded($bad));
fails(fn()=>$repair->audit($audit),'Unstable audit roster rejected');file_put_contents($audit,encoded($report));
leave($core,$club,'player-02');
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='changed after audit' WHERE club_slug=? AND username_key='player-04' AND achievement_key='breadth-groups-1'",[$club]);
$before=one($an,$club,'player-01');$originalCount=(int)$an->query('SELECT COUNT(*) FROM p2k_an_achievement_unlocks')->fetchColumn();
$plan=$repair->dryRun($audit);
must($plan['read_only']&&$plan['audit_candidate_types']['exact_date']===26&&$plan['audit_candidate_types']['day_date']===2&&$plan['audit_candidate_types']['precision']===1,'Exact, day and precision separated: '.json_encode($plan));
must($plan['counts']['planned_exact_date']===24&&$plan['counts']['planned_day_date']===2&&$plan['counts']['planned_precision']===1&&$plan['counts']['noncurrent']===1&&$plan['counts']['ledger_changed']===1,'Dry-run filters departed and stale rows: '.json_encode($plan));
must(same($before,one($an,$club,'player-01'))&&$repair->dryRun($audit)===$plan,'Immutable dry-run has no writes');
fails(fn()=>$repair->apply('incorrect'),'Wrong confirmation rejected');
leave($core,$club,'player-03');
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='changed after plan' WHERE club_slug=? AND username_key='player-05' AND achievement_key='breadth-groups-1'",[$club]);
sql($an,"UPDATE p2k_an_achievement_unlocks SET earned_at='2025-01-02 03:00:00' WHERE club_slug=? AND username_key='player-06' AND achievement_key='first-match'",[$club]);
$conv=one($an,$club,'player-07');$conv['earned_at']='2025-01-01 03:00:00';setRow($an,$conv);
$first=$repair->apply($plan['apply_confirmation'],1);
must(!$first['complete']&&$first['counts']['noncurrent']===1&&$first['counts']['ledger_changed']===1&&$first['counts']['replay_changed']===1&&$first['counts']['already_converged']===1,'Fresh membership, ledger, chronology, and convergence rechecked: '.json_encode($first));
$a=one($an,$club,'player-01');must($a['earned_at']==='2025-01-01 03:00:00'&&$a['earned_at_precision']==='achievement-threshold','Correct precise date');
foreach(['first_recorded_at','source_type','source_name','source_url'] as $field)must($a[$field]===$before[$field],'Retained metadata: '.$field);
must(one($an,$club,'day')['earned_at_precision']==='breadth-threshold-day'&&one($an,$club,'day')['earned_at']==='2025-02-01 12:00:00'&&one($an,$club,'day-precision')['earned_at_precision']==='breadth-threshold-day','Day date and precision');
must(one($an,$club,'collector','collector-25')['earned_at_precision']==='collector-threshold'&&one($an,$club,'collector-day','collector-25')['earned_at_precision']==='collector-threshold-day','Collector precisions fit schema');
$journal=decodeFile($work.'/batch-0001.json');
unlink($work.'/batch-0001.applied.json');
$recovered=$repair->apply($plan['apply_confirmation'],1);
must(!$recovered['complete']&&same($a,one($an,$club,'player-01')),'Interrupted postcommit replay idempotent');
foreach($journal['operations'] as $op)setRow($an,$op['before']);unlink($work.'/batch-0001.applied.json');
leave($core,$club,'player-01');
fails(fn()=>$repair->apply($plan['apply_confirmation'],1),'Interrupted precommit retry must not update a newly departed player');
must(same($before,one($an,$club,'player-01')),'No writes in retry with departed member');
sql($core,"UPDATE p2k_tp_members SET current_member=1 WHERE club_slug=? AND username_key='player-01'",[$club]);
$recovered=$repair->apply($plan['apply_confirmation'],1);
must(!$recovered['complete']&&same($a,one($an,$club,'player-01')),'Interrupted precommit resumes with same evidence');
$done=$repair->apply($plan['apply_confirmation']);
must($done['complete']&&$done['counts']['corrected_exact_date']===20&&$done['counts']['corrected_day_date']===2&&$done['counts']['corrected_precision']===1,'Expected final counts: '.json_encode($done));
must($repair->apply($plan['apply_confirmation'])===$done,'Apply repeat idempotent');
foreach($protected as $u=>$pre)must(same($pre,awards($an,$club,$u)),'Protected rows untouched: '.$u);
must((int)$an->query('SELECT COUNT(*) FROM p2k_an_achievement_unlocks')->fetchColumn()===$originalCount,'Ownership count unchanged');
$second=decodeFile($work.'/batch-0002.json');$conflict=one($an,$club,'player-25');$drift=$conflict;$drift['source_name']='external change';setRow($an,$drift);
fails(fn()=>$repair->rollback($done['rollback_confirmation']),'Rollback conflict must fail closed');
must(same($drift,one($an,$club,'player-25'))&&same($a,one($an,$club,'player-01')),'No partial writes in conflicting rollback batch');
setRow($an,$conflict);leave($core,$club,'player-01'); // Explicit rollback restores even if subsequently departed.
$rolled=$repair->rollback($done['rollback_confirmation']);
must($rolled['complete']&&$rolled['counts']['original_rows_restored']===23,'Exact rollback count');
foreach([$journal,$second] as $j)foreach($j['operations'] as $op){$a=$op['after'];must(same(one($an,$club,$a['username_key'],$a['achievement_key']),$op['before']),'Exact rollback row');}
foreach($protected as $u=>$pre)must(same($pre,awards($an,$club,$u)),'Protected rows remain untouched: '.$u);
must($repair->rollback($done['rollback_confirmation'])===$rolled,'Rollback repeat idempotent');
fails(fn()=>$repair->apply($plan['apply_confirmation']),'Apply after rollback forbidden');
echo "PASS ACH-E MariaDB: qualified exact/day/precision corrections only; strict full-audit validation; current-member revalidation; immutable ownership/source/discovery; dry-run, checksum gate, bounded application, drift, interrupted recovery and exact conflict-safe rollback\n";
