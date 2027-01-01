<?php
declare(strict_types=1);
// Disposable MariaDB only, with actual application schema and maintenance entry.
require_once __DIR__.'/../server/team-points/src/bootstrap.php';
use P2K\TeamPoints\{AnalyticsBuilder,AnalyticsRefreshRuntime,CareerProgression};
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function db(string $name):PDO{return new PDO('mysql:host=127.0.0.1;port='.(getenv('MAD_DB_PORT')?:'3306').';dbname='.$name.';charset=utf8mb4','root',(string)getenv('MAD_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
function schema(PDO $db,string $path):void{foreach(preg_split('/;\s*(?:\r?\n|$)/',file_get_contents($path)) as $sql)if(trim($sql)!=='')$db->exec($sql);}
function sql(PDO $db,string $query,array $params=[]):void{$q=$db->prepare($query);$q->execute($params);}
function awards(PDO $an,string $club,string $user):array{$q=$an->prepare("SELECT * FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key=? AND achievement_key LIKE 'seniority-%' ORDER BY achievement_key");$q->execute([$club,$user]);return array_column($q->fetchAll(),null,'achievement_key');}
must(getenv('MAD_DB_PASSWORD')!==false,'Requires disposable MariaDB fixture credentials');
$admin=db('mysql');
$admin->exec('CREATE DATABASE j_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE j_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('j_core');$an=db('j_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='j-seniority-fixture';$runtime=sys_get_temp_dir().'/p2k-j-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
$now=time();$old=gmdate('Y-m-d H:i:s',$now-1100*86400);$recent=gmdate('Y-m-d H:i:s',$now-3*86400);
$members=['founder'=>[1,$old],'rejoined'=>[1,$recent],'unknown'=>[1,null],'departed'=>[0,$old],'old-alias'=>[0,$old]];
for($i=1;$i<=20;$i++)$members[sprintf('backfill%02d',$i)]=[1,$old];
foreach($members as $u=>[$current,$joined])sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,?,?,'2020-01-01','2020-01-01')",[$club,$u,$u,$current,$joined]);
sql($core,"INSERT INTO p2k_miac_canonical_map(club_slug,username_key,canonical_username_key,canonical_username,resolution_reason,identity_map_generation,conflict,updated_at) VALUES(?, 'old-alias','rejoined','rejoined','admin_confirmed',1,0,'2020-01-01')",[$club]);
$expected=CareerProgression::seniorityProgress(['current_member'=>1,'joined_at'=>$old],$now);
function seed(PDO $an,string $club,string $user,string $key,string $at):void{sql($an,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,first_recorded_at,last_verified_at) VALUES(?,?,?,?,'membership-threshold','2020-01-01','2020-01-01')",[$club,$user,$key,$at]);}
foreach($expected as $key=>$v)if($key!=='seniority-3y'&&$v['earned_at']!==null)seed($an,$club,'founder',$key,$v['earned_at']);
seed($an,$club,'rejoined','seniority-2y','2020-01-01 10:00:00');
$oldFounder=awards($an,$club,'founder');$oldRejoined=awards($an,$club,'rejoined');
$builder=new AnalyticsBuilder($core,$an);[$marker,$lock]=AnalyticsRefreshRuntime::paths($club,'achievements');
$watermark=$builder->achievementSourceWatermark($club);
sql($an,"INSERT INTO p2k_an_refresh_state(club_slug,domain_key,source_watermark,refreshed_at,row_count) VALUES(?,'achievements',?,UTC_TIMESTAMP(),6)",[$club,$watermark]);
file_put_contents($marker,json_encode(['completed_epoch'=>time(),'result'=>['mca_repair_revision'=>1]]));
$queuePath=preg_replace('/\.json$/D','-queue.json',$marker);
file_put_contents($queuePath,json_encode(['watermark'=>$watermark,'targets'=>[],'cursor'=>0,'mca_repair_revision'=>0]));
$legacy=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($legacy['refreshed'])&&$legacy['seniority_repair_revision']===0,'Old pending queue cannot mark new repair completed');
$first=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($first['partial'])&&$first['processed']===20&&$first['total']===21,'Matching unchanged watermark still forces targeted 20-user repair');
$second=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($second['refreshed'])&&$second['seniority_repair_revision']===1&&$second['processed']===21&&$second['seniority_due_users']===21,'Repair resumes and completes');
$newFounder=awards($an,$club,'founder');
must($newFounder['seniority-3y']['earned_at']===$expected['seniority-3y']['earned_at'],'Exact three-year award, not acquisition time');
foreach($oldFounder as $key=>$row)must($newFounder[$key]===$row,'Previously earned row unchanged: '.$key);
must(awards($an,$club,'rejoined')===$oldRejoined,'Genuine rejoin retains existing award, no new premature award');
foreach(['unknown','departed','old-alias'] as $name)must(awards($an,$club,$name)===[],'No fabricated award: '.$name);
for($i=1;$i<=20;$i++)must(isset(awards($an,$club,sprintf('backfill%02d',$i))['seniority-3y']),'All due backfills repaired');
must($builder->refreshAchievementsIfDue($club,1800)['ran']===false,'Completed repair respects ordinary throttle');
// Simulate a newly due but not-yet-attributed milestone without changing any source watermark.
// Time-only selector itself is tested to the exact second by j217_seniority.php.
sql($an,"DELETE FROM p2k_an_achievement_unlocks WHERE club_slug=? AND username_key='founder' AND achievement_key='seniority-3y'",[$club]);
$state=json_decode(file_get_contents($marker),true);$state['completed_epoch']=time()-1801;file_put_contents($marker,json_encode($state));
must($builder->achievementSourceWatermark($club)===$watermark,'No source changes');
$next=$builder->refreshAchievementsIfDue($club,1800);
must(!empty($next['refreshed'])&&$next['processed']===1&&$next['seniority_due_users']===1,'Normal timed sweep finds due inactive member without source changes');
must(awards($an,$club,'founder')['seniority-3y']['earned_at']===$expected['seniority-3y']['earned_at'],'Automatic timed sweep attributes anniversary date');
must(CareerProgression::seniorityDueUsers($core,$an,$club)===[],'Reconciliation complete and idempotent');
echo "PASS J MariaDB: existing queue respected; bounded repair and time-only convergence; exact dates, old awards preserved, no premature or unknown-date grants\n";
