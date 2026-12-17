<?php
declare(strict_types=1);
use P2K\Green\{AcquisitionReuse as R,RegistrationRoster,AttestedObservations,GreenRepository};
require_once dirname(__DIR__).'/server/team-points-green/src/AcquisitionReuse.php';
require_once dirname(__DIR__).'/server/team-points-green/src/AttestedObservations.php';
function must(bool $ok,string $m):void{if(!$ok)throw new RuntimeException('GAO1 '.$m);}
function setup(PDO $db):void{
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $sql=file_get_contents(dirname(__DIR__).'/server/team-points-green/sql/core-schema.sql');
        foreach(['p2k_g_players','p2k_g_recruitment_facts','p2k_g_matches','p2k_g_match_players'] as $name){
            must(preg_match('/CREATE TABLE IF NOT EXISTS '.preg_quote($name,'/').' \(.*?^\s*\) ENGINE=[^;]+;/ms',$sql,$m)===1,'actual schema '.$name);
            $db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$m[0]));
        }
    }else{
        $db->exec("CREATE TABLE p2k_g_players(chess_player_id TEXT PRIMARY KEY,username_key TEXT,username TEXT,current_member INT,account_status TEXT,daily_rating INT,chess960_rating INT,stats_checked_at TEXT);
CREATE TABLE p2k_g_recruitment_facts(chess_player_id TEXT,kind TEXT,username_key TEXT,observed_at INT,value_num NUMERIC,PRIMARY KEY(chess_player_id,kind));
CREATE TABLE p2k_g_matches(match_id INTEGER PRIMARY KEY,api_url TEXT,name TEXT,opponent_name TEXT,opponent_url TEXT,status TEXT,index_bucket TEXT,club_verified INT,verified_club_slug TEXT,trusted_legacy INT,fact_source TEXT,rules TEXT,time_class TEXT,time_control TEXT,max_rating INT,max_rating_state TEXT,min_rating INT,min_team_players INT,max_team_players INT,registration_roster_hash TEXT,start_epoch INT,board_count INT,p2k_score NUMERIC,opponent_score NUMERIC,is_void INT,payload_hash TEXT,last_http_status INT,last_verified_at TEXT);
CREATE TABLE p2k_g_match_players(match_id INT,username_key TEXT,username TEXT,is_p2k INT,board_no INT,start_rating INT,PRIMARY KEY(match_id,username_key));");
    }
}
function tests(PDO $db):void{
    setup($db);$now=time();$stamp=gmdate('Y-m-d H:i:s',$now-20);
    $db->prepare("INSERT INTO p2k_g_players(chess_player_id,username_key,username,current_member,account_status,daily_rating,chess960_rating,stats_checked_at) VALUES(101,'alpha','Alpha',1,'basic',1600,1700,?)")->execute([$stamp]);
    $db->exec("INSERT INTO p2k_g_players(chess_player_id,username_key,username,current_member,account_status,daily_rating) VALUES(102,'former','Former',0,'basic',1500)");
    $profile=['player_id'=>101,'username'=>'Alpha','status'=>'basic','last_online'=>$now-40];
    $stats=['chess_daily'=>['record'=>['timeout_percent'=>2.5]]];
    must(R::observe($db,'alpha','profile',$profile,$now-20),'valid worker profile');
    must(!R::observe($db,'alpha','profile',array_replace($profile,['player_id'=>102]),$now-10),'identity conflict');
    must(!R::observe($db,'alpha','profile',$profile,$now-21),'older profile does not advance');
    must(R::observe($db,'alpha','stats',$stats,$now-20),'valid timeout');
    $repo=new GreenRepository($db,$db,'promote-to-king');
    $url='https://api.chess.com/pub/player/alpha/games';
    $resource=AttestedObservations::resource($url,'promote-to-king');
    must($resource!==null&&$resource['kind']==='games','only current-game endpoint');
    must(AttestedObservations::resource($url.'/2026/12','promote-to-king')===null,'archive is not load');
    $trusted=AttestedObservations::trusted(['status_code'=>200,'consumer'=>'oauth-attested-v2917:'.($now-20),'_fetched_epoch'=>$now-19,'body_json'=>'{"games":[]}'],$now);
    must($trusted!==null&&AttestedObservations::apply($repo,$resource,$url,$trusted)['accepted'],'zero games via attested observation');
    must(!R::observe($db,'alpha','games',['games'=>[['bad'=>1]]],$now-10),'malformed games cannot replace complete list');
    $f=R::recruitment($db,'chess',$now);
    must(count($f)===1&&$f['alpha']['rating']===1600&&$f['alpha']['activity']['value']===$now-40&&$f['alpha']['timeout']['value']===2.5&&$f['alpha']['load']['value']===0,'bulk independent facts');
    must(R::recruitment($db,'chess960',$now)['alpha']['rating']===1700,'variant rating');
    must(!isset(R::recruitment($db,'chess',$now+3601)['alpha']['load']),'load expiry');
    must(!isset(R::recruitment($db,'chess',$now+86401)['alpha']['timeout']),'timeout expiry');
    must(R::recruitment($db,'chess',$now+259201)['alpha']['rating']===null,'rating expiry');
    must(R::invalidate($db,'alpha','stats',$now-10),'terminal checkpoint invalidation');
    $f=R::recruitment($db,'chess',$now)['alpha'];must($f['rating']===null&&!isset($f['timeout']),'terminal stats cannot validate old rating');
    $db->exec("UPDATE p2k_g_players SET username='Renamed',username_key='renamed' WHERE chess_player_id=101");
    $f=R::recruitment($db,'chess',$now)['renamed'];must(!isset($f['activity'])&&!isset($f['load']),'rename binds observations to actual acquired identity');
    $m=['match_id'=>100,'api_url'=>'https://api.chess.com/pub/match/100','name'=>'Fixture','opponent_name'=>'Rivals','opponent_url'=>'https://www.chess.com/club/rivals','status'=>'finished','index_bucket'=>'finished','club_verified'=>1,'verified_club_slug'=>'promote-to-king','trusted_legacy'=>0,'fact_source'=>'api','rules'=>'chess','time_class'=>'daily','time_control'=>'86400','max_rating'=>1800,'max_rating_state'=>'capped','min_rating'=>0,'min_team_players'=>1,'max_team_players'=>0,'registration_roster_hash'=>null,'start_epoch'=>$now-7200,'board_count'=>1,'p2k_score'=>1.5,'opponent_score'=>0.5,'is_void'=>0,'payload_hash'=>str_repeat('a',64),'last_http_status'=>200,'last_verified_at'=>gmdate('Y-m-d H:i:s',$now-100000)];
    $players=[['username_key'=>'alpha','username'=>'Alpha','is_p2k'=>1,'board_no'=>1,'start_rating'=>1600],['username_key'=>'rival','username'=>'Rival','is_p2k'=>0,'board_no'=>1,'start_rating'=>1500]];
    $p=R::analyzerProjection($m,$players,'promote-to-king',$now);
    must($p!==null&&$p['detail']['boards']===1&&$p['detail']['teams']['team1']['score']===1.5,'complete historical Green detail');
    must(R::analyzerProjection($m,[$players[0]],'promote-to-king',$now)===null,'partial lineup withheld');
    must(R::analyzerProjection(array_replace($m,['last_http_status'=>404]),$players,'promote-to-king',$now)['prior_http_status']===404,'protected historical 404 facts reusable');
    must(R::analyzerProjection(array_replace($m,['last_http_status'=>410]),$players,'promote-to-king',$now)===null,'410 not reused');
    must(R::analyzerProjection(array_replace($m,['fact_source'=>'trusted_legacy_csv','trusted_legacy'=>1]),$players,'promote-to-king',$now)===null,'no synthetic raw legacy facts');
    $active=array_replace($m,['status'=>'in_progress','index_bucket'=>'in_progress','last_verified_at'=>gmdate('Y-m-d H:i:s',$now-301)]);
    must(R::analyzerProjection($active,$players,'promote-to-king',$now)===null,'stale active match withheld');
    $active['last_verified_at']=gmdate('Y-m-d H:i:s',$now-300);
    must(R::analyzerProjection($active,$players,'promote-to-king',$now)!==null,'active five-minute boundary');
    $reg=array_replace($active,['status'=>'registered','index_bucket'=>'registered','board_count'=>null,'p2k_score'=>null,'opponent_score'=>null]);
    $players[]=['username_key'=>'extra','username'=>'Extra','is_p2k'=>1,'board_no'=>null,'start_rating'=>1400];
    $reg['registration_roster_hash']=RegistrationRoster::signature($players);
    $p=R::analyzerProjection($reg,$players,'promote-to-king',$now);
    must($p!==null&&!isset($p['detail']['boards'])&&count($p['detail']['teams']['team1']['players'])===2,'unpaired signed registration without invented board count');
    must(R::analyzerProjection($reg,array_slice($players,0,2),'promote-to-king',$now)===null,'signed roster integrity');
    must(R::analyzerProjection(array_replace($reg,['max_rating_state'=>'unavailable']),$players,'promote-to-king',$now)===null,'unknown restriction not invented');
    foreach([$m,$reg] as $i=>$row){
        $row['match_id']=100+$i;
        $db->prepare('INSERT INTO p2k_g_matches('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
        foreach($i?$players:array_slice($players,0,2) as $pl){
            $pl=['match_id'=>100+$i]+$pl;
            $db->prepare('INSERT INTO p2k_g_match_players('.implode(',',array_keys($pl)).') VALUES('.implode(',',array_fill(0,count($pl),'?')).')')->execute(array_values($pl));
        }
    }
    $batch=R::analyzerBatch($db,'promote-to-king',[100,101,999],$now);
    must(count($batch)===2&&isset($batch[100],$batch[101]),'indexed batch returns only qualified matches');
    echo "PASS GAO1 ".$db->getAttribute(PDO::ATTR_DRIVER_NAME)." facts, stable identity, expiry, terminal handling, attested game load, Green analyzer projection and batch\n";
}
tests(new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]));
if(getenv('P2K_TEST_CLUB_MYSQL_DSN'))tests(new PDO(getenv('P2K_TEST_CLUB_MYSQL_DSN'),'root','fixture-password',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]));
