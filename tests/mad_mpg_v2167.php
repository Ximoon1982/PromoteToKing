<?php
declare(strict_types=1);
// Isolated disposable MariaDB service, real production schemas and builder.
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,AnalyticsRefreshRuntime,CareerProgression,LiveRanksService,Repository};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function db(string $name):PDO{return new PDO('mysql:host=127.0.0.1;port='.(getenv('MAD_DB_PORT')?:'3306').';dbname='.$name.';charset=utf8mb4','root',(string)getenv('MAD_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
function schema(PDO $db,string $path):void{foreach(preg_split('/;\s*(?:\r?\n|$)/',file_get_contents($path)) as $sql)if(trim($sql)!=='')$db->exec($sql);}
function sql(PDO $db,string $query,array $params=[]):void{$q=$db->prepare($query);$q->execute($params);}
$admin=db('mysql');
$admin->exec('CREATE DATABASE mad_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE mad_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('mad_core');$an=db('mad_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='mad-fixture';$runtime=sys_get_temp_dir().'/p2k-mad-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
$users=['alpha'];for($i=1;$i<=20;$i++)$users[]=sprintf('player%02d',$i);
foreach(array_merge($users,['old-alpha']) as $u)sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,first_seen_at,last_seen_at) VALUES(?,?,?,'2020-01-01','2026-03-16')",[$club,$u,$u]);
sql($core,"INSERT INTO p2k_miac_canonical_map(club_slug,username_key,canonical_username_key,canonical_username,resolution_reason,identity_map_generation,conflict,updated_at) VALUES(?, 'old-alpha','alpha','alpha','admin_confirmed',1,0,'2026-01-01')",[$club]);
$members=$core->query("SELECT username_key,member_id FROM p2k_tp_members")->fetchAll();$ids=array_column($members,'member_id','username_key');
for($i=1;$i<=11;$i++){
    $d=$i<=10?'2026-01-10':'2026-03-16';$at=$d.' 10:00:00';
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,status,rules,start_time,end_time,board_count,is_void) VALUES(?,?,'Fixture match','finished','chess','2026-01-01',?,1,?)",[$club,$i,$at,$i===11?0:0]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,finished_game_count,first_discovered_at,last_discovered_at) VALUES(?,?,1,1,'2026-01-01',?)",[$ids[$i<=5?'old-alpha':'alpha'],$i,$at]);$board=$core->lastInsertId();
    sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,1,?,'win',2,?)",[$board,$at,$at]);
}
foreach([[1,'2026-01-10','2026-01-10','known',1001],[2,null,'2026-03-20','upload-fallback',1002]] as [$f,$actual,$effective,$precision,$arena]){
    sql($an,"INSERT INTO p2k_lr_files(id,club_slug,original_name,stored_name,sha256,size_bytes,uploaded_at,arena_id,actual_event_date,effective_event_date,event_date_precision,status,processed_at) VALUES(?,?,?,?,?,100,'2026-03-20',?,?,?,?, 'processed','2026-03-20')",[$f,$club,'arena-'.$f.'.csv','arena-'.$f.'.csv',str_repeat((string)$f,64),$arena,$actual,$effective,$precision]);
}
sql($an,"INSERT INTO p2k_lr_arena_acquisition(club_slug,arena_id,arena_slug,arena_url,event_date,date_precision,discovered_at,updated_at) VALUES(?,1002,'arena-2','https://www.chess.com/tournament/live/arena/1002','2026-03-15','index-visible-date','2026-03-20','2026-03-20')",[$club]);
foreach($users as $i=>$u){
    foreach([1,2] as $f){
        $raw=$u==='alpha'&&$f===1?'old-alpha':$u;$score=$u==='alpha'?($f===1?80:78):25;
        sql($an,"INSERT INTO p2k_lr_source_rows(club_slug,file_id,source_row_no,raw_username_key,raw_username,score,rank_value,source_event_key,captured_at) VALUES(?,?,?,?,?,?,10,?,'2026-03-20')",[$club,$f,$i+1,$raw,$raw,$score,(string)$f]);
        sql($an,"INSERT INTO p2k_lr_attributions(club_slug,file_id,source_row_no,raw_username_key,raw_username,canonical_username_key,canonical_username,resolution_reason,identity_map_generation,conflict,attributed_at) VALUES(?,?,?,?,?,?,?,'self',1,0,'2026-03-20')",[$club,$f,$i+1,$raw,$raw,$u,$u]);
    }
    sql($an,"INSERT INTO p2k_lr_players(club_slug,username_key,username,total_points,arena_count,current_member,updated_at) VALUES(?,?,?,?,2,1,'2026-03-20')",[$club,$u,$u,$u==='alpha'?158:50]);
}
sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?, 'alpha','live-rank-pawn','2026-01-10 12:00:00','mca-event-date','mca','arena-1.csv','https://www.chess.com/tournament/live/arena/arena-1','2026-01-11','2026-03-01'),(?,'alpha','live-rank-knight',NULL,'first-recorded','mca',NULL,NULL,'2026-03-21','2026-03-21')",[$club,$club]);
$builder=new AnalyticsBuilder($core,$an);
[$marker,$lock]=AnalyticsRefreshRuntime::paths($club,'achievements');
$watermark=$builder->achievementSourceWatermark($club);
sql($an,"INSERT INTO p2k_an_refresh_state(club_slug,domain_key,source_watermark,refreshed_at,row_count) VALUES(?,'achievements',?,'2030-01-01',2)",[$club,$watermark]);
file_put_contents($marker,json_encode(['completed_epoch'=>time(),'result'=>['refreshed'=>true]]));
$first=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($first['partial'])&&$first['processed']===20&&$first['total']===21,'Repair must force bounded first batch even with matching watermark');
$second=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($second['refreshed'])&&$second['mca_repair_revision']===1&&$second['processed']===21,'Repair resumes and completes');
function mcaRows(PDO $an,string $club):array{$q=$an->prepare("SELECT * FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key='alpha' AND source_type='mca' ORDER BY achievement_key");$q->execute([$club]);return $q->fetchAll();}
$before=mcaRows($an,$club);$by=array_column($before,null,'achievement_key');
must($by['live-rank-pawn']['earned_at']==='2026-01-10 12:00:00'&&$by['live-rank-pawn']['first_recorded_at']==='2026-01-11 00:00:00','Existing date and first-recorded retained');
must($by['live-rank-knight']['earned_at']==='2026-03-15 12:00:00'&&$by['live-rank-knight']['earned_at_precision']==='mca-event-date'&&$by['live-rank-knight']['first_recorded_at']==='2026-03-21 00:00:00','Missing knight date repaired from verified discovery date');
$builder->refreshAchievementPlayers($club,['alpha']);$after=mcaRows($an,$club);
must($before===$after,'Repeated maintenance must retain every MCA row without rewrites');
$events=CareerProgression::mcaEvents($an,$club,['alpha']);CareerProgression::validateMca($events,CareerProgression::mcaPlayers($an,$club,['alpha']));
$live=CareerProgression::build($events,LiveRanksService::thresholds(),'mca',158.0);
must($live['reconciled']&&array_column($live['monthly'],'month')===['2026-01','2026-02','2026-03']&&array_column($live['monthly'],'points')===[80.0,0.0,78.0],'Canonical MCA career, zero month and exact total');
$milestones=array_column($live['milestones'],null,'key');must($milestones['live-rank-knight']['at']===$by['live-rank-knight']['earned_at']&&$milestones['live-rank-knight']['points']===158.0,'Graph and achievement threshold crossing agree');
$dailyEvents=CareerProgression::dailyEvents($core,$club,['alpha','old-alpha']);$daily=CareerProgression::build($dailyEvents,Repository::dailyRankDefinitions(),'daily',11.0);
must($daily['reconciled']&&$daily['total_points']===11.0&&count($daily['monthly'])===3&&$daily['milestones'][0]['points']===10.0&&$daily['milestones'][0]['date']==='2026-01-10','Daily alias history and exact crossing');
sql($an,"UPDATE p2k_lr_players SET total_points=159 WHERE club_slug=? AND username_key='alpha'",[$club]);
try{$builder->refreshAchievementPlayers($club,['alpha']);throw new LogicException('Mismatch accepted');}catch(RuntimeException $e){must(str_contains($e->getMessage(),'differs from published projection'),'Expected mismatch');}
must(mcaRows($an,$club)===$before,'Mismatch preserves all old awards');
sql($an,"UPDATE p2k_lr_players SET total_points=158 WHERE club_slug=? AND username_key='alpha'",[$club]);
sql($an,"UPDATE p2k_lr_files SET actual_event_date='2026-01-11',effective_event_date='2026-01-11' WHERE id=1",[]);
sql($an,"UPDATE p2k_lr_arena_acquisition SET event_date='2026-03-16' WHERE arena_id=1002",[]);
$an->exec("CREATE TRIGGER mad_fail BEFORE UPDATE ON p2k_an_achievement_unlocks FOR EACH ROW BEGIN IF NEW.achievement_key='live-rank-knight' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected MCA write failure'; END IF; END");
try{$builder->refreshAchievementPlayers($club,['alpha']);throw new LogicException('Injected write failure ignored');}catch(PDOException $e){must(str_contains($e->getMessage(),'injected MCA write failure'),'Expected injected failure');}
must(mcaRows($an,$club)===$before,'Partial MCA updates rolled back atomically');
$an->exec("DROP TRIGGER mad_fail");
$builder->refreshAchievementPlayers($club,['alpha']);$fixed=array_column(mcaRows($an,$club),null,'achievement_key');
must($fixed['live-rank-pawn']['earned_at']==='2026-01-11 12:00:00'&&$fixed['live-rank-knight']['earned_at']==='2026-03-16 12:00:00','Corrected source chronology updates authoritative dates');
$unknown=CareerProgression::build([['at'=>'2026-01-01 12:00:00','score'=>80,'precision'=>'mca-upload-fallback'],['at'=>'2026-03-15 12:00:00','score'=>78,'precision'=>'mca-event-date'],['at'=>null,'score'=>10,'precision'=>'mca-undated']],LiveRanksService::thresholds(),'mca',168.0);
must($unknown['reconciled']&&$unknown['undated_points']===10.0&&$unknown['dated_points']===158.0&&$unknown['milestones'][1]['estimated']&&$unknown['milestones'][1]['precision']==='mca-history-estimated','Unknown dates remain unplotted, chronology estimate propagated');
$fixture=['ok'=>true,'meta'=>['achievement_total'=>150],'player'=>['username'=>'alpha','current_member'=>true,'points'=>11,'rank'=>['key'=>'pawn','name'=>'Pawn','framed_image'=>'01_Pawn_10_points.png'],'live'=>['points'=>158,'arenas'=>2,'rank'=>LiveRanksService::thresholds()[1],'rank_name'=>'Live Knight'],'monthly'=>$daily['monthly'],'daily_career'=>$daily,'live_career'=>$live,'achievements'=>[['key'=>'live-rank-knight','label'=>'Live Knight','earned_at'=>$by['live-rank-knight']['earned_at'],'earned_at_precision'=>'mca-event-date']]]];
if(isset($argv[1]))file_put_contents($argv[1],json_encode($fixture,JSON_THROW_ON_ERROR));
echo "PASS MAD real MariaDB 21-player repair, repeated refresh, verified dates, canonical aliases, mismatch and transaction rollback; MPG career reconciliation, gap months, unknown dates, exact thresholds\n";
