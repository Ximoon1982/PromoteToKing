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
$admin->exec('CREATE DATABASE ach_h_core CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$admin->exec('CREATE DATABASE ach_h_analytics CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$core=db('ach_h_core');$an=db('ach_h_analytics');$root=dirname(__DIR__);
schema($core,$root.'/server/team-points/sql/core-schema.sql');
schema($core,$root.'/server/team-points-green/sql/core-schema.sql');
schema($an,$root.'/server/team-points/sql/analytics-schema.sql');
$club='promote-to-king';$runtime=sys_get_temp_dir().'/p2k-ach-h-'.bin2hex(random_bytes(6));mkdir($runtime,0700);
$config=$runtime.'/config.php';file_put_contents($config,'<?php return '.var_export(['storage'=>['runtime_dir'=>$runtime],'app'=>['club_slug'=>$club]],true).';');putenv('P2K_TP_CONFIG='.$config);
function member(PDO $core,string $club,string $u):int{sql($core,"INSERT INTO p2k_tp_members(club_slug,username_key,username,current_member,joined_at,first_seen_at,last_seen_at) VALUES(?,?,?,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$club,$u,$u]);return(int)$core->lastInsertId();}
function matchBoard(PDO $core,string $club,int $id,int $u,string $status,?string $start,int $void=0):int{
    $url='https://www.chess.com/club/matches/'.$id;
    sql($core,"INSERT INTO p2k_tp_match_metadata(club_slug,match_id,match_name,match_url,status,start_time,board_count,is_league,rules,is_void,opponent_slug) VALUES(?,?,?, ?,?,?,250,1,'chess960',?,'opponents')",[$club,$id,'1WL fixture '.$id,$url,$status,$start,$void]);
    sql($core,"INSERT INTO p2k_tp_boards(member_id,match_id,board_no,first_discovered_at,last_discovered_at) VALUES(?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$u,$id]);
    return(int)$core->lastInsertId();
}
function game(PDO $core,int $b,int $seq,string $end,int $points):void{sql($core,"INSERT INTO p2k_tp_games(board_id,sequence_no,game_end_utc,result_code,points_x2,verified_at) VALUES(?,?,?,'win',?,UTC_TIMESTAMP())",[$b,$seq,$end,$points]);}



require_once $root.'/tools/achievement-concurrent-chronology-audit.php';
require_once $root.'/tools/achievement-concurrent-meta-remediation.php';
use P2K\ConcurrentChronologyAudit as G;
use P2K\ConcurrentMetaRepair as H;
use P2K\TeamPoints\CareerProgression as C;
function fails(callable $fn,string $message):void{
    try{$fn();}catch(Throwable $e){return;}
    throw new RuntimeException($message);
}
function seed(PDO $db,string $club,string $u,string $key,?string $at,string $p,?string $type=null,string $url='',string $recorded='2026-01-01 00:00:00'):void{
    sql($db,"INSERT INTO p2k_an_achievement_unlocks(club_slug,username_key,achievement_key,earned_at,earned_at_precision,source_type,source_name,source_url,first_recorded_at,last_verified_at) VALUES(?,?,?,?,?,?,?,?,?,?)",[$club,$u,$key,$at,$p,$type,$type?'old source':null,$url,$recorded,$recorded]);
}
function leave(PDO $db,string $club,string $u):void{sql($db,"UPDATE p2k_tp_members SET current_member=0 WHERE club_slug=? AND username_key=?",[$club,$u]);}
function setRow(PDO $db,array $row):void{sql($db,"UPDATE p2k_an_achievement_unlocks SET earned_at=?,earned_at_precision=?,source_type=?,source_name=?,source_url=?,first_recorded_at=?,last_verified_at=? WHERE club_slug=? AND username_key=? AND achievement_key=?",array_map(static fn($k)=>$row[$k],['earned_at','earned_at_precision','source_type','source_name','source_url','first_recorded_at','last_verified_at','club_slug','username_key','achievement_key']));}
$an->exec("SET SESSION sql_mode='STRICT_ALL_TABLES'");
$users=['a-day','b-missing','c-missing-date','d-converged','e-departing','f-drift','g-source','h-late','i-possible','j-former'];
for($i=1;$i<=25;$i++)$users[]=sprintf('player-%02d',$i);
$before=[];$boards=[];
foreach($users as $i=>$u){
    $mid=member($core,$club,$u);
    for($j=0;$j<3;$j++){
        $match=991000+$i*10+$j;$boards[$u][]=$match;
        $board=matchBoard($core,$club,$match,$mid,$u==='i-possible'?'in_progress':'finished',sprintf('2025-01-%02d 00:00:00',$j+1));
        if($u!=='i-possible'){
            sql($core,"UPDATE p2k_tp_match_metadata SET end_time='2025-01-20 00:00:00',result='win',p2k_score=2,opponent_score=1 WHERE club_slug=? AND match_id=?",[$club,$match]);
            game($core,$board,1,'2025-01-10 00:00:00',2);game($core,$board,2,'2025-01-11 00:00:00',0);
            sql($core,"UPDATE p2k_tp_boards SET finished_game_count=2,state='complete_immutable' WHERE board_id=?",[$board]);
        }
    }
    seed($an,$club,$u,'concurrent-games-5','2025-01-02 00:00:00','reconstructed-game-inter','match','https://www.chess.com/club/matches/'.$boards[$u][1],$u==='h-late'?'2025-01-02 00:00:00':'2026-01-01 00:00:00');
    if($u!=='b-missing')seed($an,$club,$u,'breadth-groups-1',$u==='c-missing-date'?null:'2025-11-01 00:00:00','achievement-threshold');
    if($u==='a-day')seed($an,$club,$u,'mca-debut','2025-01-01 12:00:00','mca-event-date','mca');
    $before[$u]=awards($an,$club,$u);
}
leave($core,$club,'j-former');
$audit=new G\Audit($core,$an,$club);$roster=$audit->roster();$cutoff=gmdate('Y-m-d H:i:s');
$report=$runtime.'/audit.jsonl';$f=fopen($report,'x');
$s=['read_only'=>true,'scope_complete'=>false,'candidate_release'=>H\RELEASE,'public_release'=>G\BASE,'scope'=>'initial_current_roster','cutoff_utc'=>$cutoff,'initial_current_members'=>count($roster),'players_checked'=>0,'batches'=>0,'excluded_noncurrent'=>[],'simulation'=>'ACH-G guarded eligibility, existing exact concurrent correction candidates only; no simulated grants']+G\summaryTemplate();
G\writeLine($f,['type'=>'header']+$s);
foreach(array_chunk($roster,20) as $batch){
    $r=$audit->batch($batch,$cutoff);$s['players_checked']+=count($r['players']);$s['batches']++;
    foreach($r['details'] as $u=>$detail){G\aggregate($s,$detail);if($detail['base']||$detail['meta'])G\writeLine($f,['type'=>'player','username_key'=>$u]+$detail);}
}
$s['joined_during_audit']=[];$s['left_during_audit']=[];$s['scope_complete']=true;$s['completed_utc']=gmdate('Y-m-d H:i:s');$s['report_file']=$report;
G\writeLine($f,['type'=>'summary']+$s);fclose($f);
$r=H\readReport($report,$club);
must(count($r['candidates']['base'])===32,'Reviewed exact base candidate population');
must(isset($r['candidates']['meta'][H\id('b-missing','breadth-groups-1')])&&$r['candidates']['meta'][H\id('b-missing','breadth-groups-1')]['action']==='grant_exact','Exact missing dependent award');
must($r['candidates']['meta'][H\id('a-day','breadth-groups-1')]['action']==='date_day','Historical day proof');
must($r['candidates']['meta'][H\id('c-missing-date','breadth-groups-1')]['action']==='fill_exact','Missing dependent date');
foreach(['h-late','i-possible','j-former'] as $u)must(!isset($r['candidates']['base'][H\id($u,'concurrent-games-5')]),'Unsupported or former row excluded');
$lines=file($report);$invalid=$runtime.'/invalid.jsonl';file_put_contents($invalid,implode('',array_slice($lines,0,-1)));
fails(fn()=>H\readReport($invalid,$club),'Truncated audit accepted');
file_put_contents($invalid,implode('',$lines).$lines[1]);fails(fn()=>H\readReport($invalid,$club),'Trailing record accepted');
$work=$runtime.'/work';$repair=new H\Repair($core,$an,$club,$work,$report);
fails(fn()=>$repair->dryRun('meta'),'Dependent plan before base accepted');
$p=$repair->dryRun('base');must($p['audit_candidates']===32&&$p['batches']===2&&$p['counts']['planned_date_later']===32,'Base plan counts');
foreach($before as $u=>$v)must(awards($an,$club,$u)===$v,'Dry run wrote data');
fails(fn()=>$repair->apply('base','WRONG'),'Wrong token accepted');
$expected=$r['candidates']['base'][H\id('d-converged','concurrent-games-5')]['expected'];
setRow($an,array_replace($before['d-converged']['concurrent-games-5'],$expected));
leave($core,$club,'e-departing');
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='external ledger edit' WHERE club_slug=? AND username_key='f-drift' AND achievement_key='concurrent-games-5'",[$club]);
sql($core,"UPDATE p2k_tp_match_metadata SET match_name='fresh evidence source name' WHERE club_slug=? AND match_id=?",[$club,$boards['g-source'][2]]);
$partial=$repair->apply('base',$p['apply_confirmation'],1);must(!$partial['complete']&&$partial['batches_done']===1,'Partial base apply');
$appliedMarker=$work.'/base/batch-0001.applied.json';unlink($appliedMarker);
$b=$repair->apply('base',$p['apply_confirmation']);must($b['complete']&&$b['counts']['already_converged']===1&&$b['counts']['noncurrent']===1&&$b['counts']['ledger_changed']===1&&$b['counts']['replay_changed']===1,'Base revalidation and post-commit recovery');
must($b['counts']['applied_date_later']===28,'Base apply population');
foreach(['e-departing','h-late','i-possible','j-former'] as $u)must(awards($an,$club,$u)===$before[$u],'Untouched excluded ledger');
$base=awards($an,$club,'player-01')['concurrent-games-5'];must($base['earned_at']==='2025-01-03 00:00:00'&&$base['earned_at_precision']===C::CONCURRENT_PRECISION&&$base['first_recorded_at']===$before['player-01']['concurrent-games-5']['first_recorded_at'],'Exact base correction and immutable discovery');
$m=$repair->dryRun('meta');must($m['counts']['planned_grant_exact']===1&&$m['counts']['planned_fill_exact']===1&&$m['counts']['planned_date_day']===1&&$m['counts']['replay_changed']>=2&&$m['counts']['noncurrent']===1,'Actual post-base dependent proof selection');
must(!isset(awards($an,$club,'b-missing')['breadth-groups-1']),'Dependent dry run granted');
sql($an,"UPDATE p2k_an_achievement_unlocks SET earned_at='2025-11-02 00:00:00' WHERE club_slug=? AND username_key='player-02' AND achievement_key='breadth-groups-1'",[$club]);
$applied=$repair->apply('meta',$m['apply_confirmation']);must($applied['complete']&&$applied['counts']['applied_grant_exact']===1&&$applied['counts']['ledger_changed']===1,'Dependent apply and drift skip');
must(awards($an,$club,'b-missing')['breadth-groups-1']['earned_at']==='2025-01-03 00:00:00','Exact dependent grant');
must(awards($an,$club,'a-day')['breadth-groups-1']['earned_at_precision']==='breadth-threshold-day','Day not false exact');
must(awards($an,$club,'c-missing-date')['breadth-groups-1']['earned_at']==='2025-01-03 00:00:00','Missing date filled');
fails(fn()=>$repair->rollback('base',$b['rollback_confirmation']),'Base rollback allowed before meta');
$conflict=awards($an,$club,'player-25')['breadth-groups-1'];
sql($an,"UPDATE p2k_an_achievement_unlocks SET source_name='external conflict' WHERE club_slug=? AND username_key='player-25' AND achievement_key='breadth-groups-1'",[$club]);
fails(fn()=>$repair->rollback('meta',$applied['rollback_confirmation']),'Rollback conflict not detected');
setRow($an,$conflict);
$rm=$repair->rollback('meta',$applied['rollback_confirmation']);must($rm['complete']&&$rm['counts']['new_grant_removed']===1,'Dependent reversal');
$rb=$repair->rollback('base',$b['rollback_confirmation']);must($rb['complete']&&$rb['counts']['original_rows_restored']===28,'Base reversal');
foreach($before as $u=>$v){if(in_array($u,['d-converged','f-drift','player-02'],true))continue;must(awards($an,$club,$u)===$v,'Full original row restoration: '.$u);}
must(awards($an,$club,'f-drift')['concurrent-games-5']['source_name']==='external ledger edit','External edit overwritten');
must(awards($an,$club,'player-02')['breadth-groups-1']['earned_at']==='2025-11-02 00:00:00','External dependent edit overwritten');
fails(fn()=>$repair->apply('base',$p['apply_confirmation']),'Apply after rollback permitted');
echo "PASS ACH-H real MariaDB: reviewed scope, exact/day proof, current roster, dry-run, independent confirmation, resume, drift rejection, grant/date, rollback order and conflict preservation\n";
