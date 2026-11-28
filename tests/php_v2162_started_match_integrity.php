<?php
declare(strict_types=1);
require __DIR__.'/../server/team-points-green/src/GreenRepository.php';
use P2K\Green\GreenRepository;

$dsn=getenv('P2K_TEST_DSN')?:'mysql:host=127.0.0.1;port=3306;dbname=p2k_test;charset=utf8mb4';
$db=new PDO($dsn,'root',getenv('P2K_TEST_PASSWORD')?:'test-only',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='p2k_test')throw new RuntimeException('Refuse non-test DB');
$db->exec(file_get_contents(__DIR__.'/../server/team-points-green/sql/core-schema.sql'));
$r=new GreenRepository($db,$db,'promote-to-king');
function ok(bool $yes,string $message):void{if(!$yes)throw new RuntimeException('FAIL '.$message);echo "PASS $message\n";}
function one(PDO $db,string $sql):array{return $db->query($sql)->fetch()?:[];}
function hist(PDO $db,int $id):array{
    $out=[];
    foreach(['point_events','games','boards','match_players'] as $t)$out[$t]=(int)$db->query("SELECT COUNT(*) FROM p2k_g_$t WHERE match_id=$id")->fetchColumn();
    $out['points']=(float)$db->query("SELECT COALESCE(SUM(points),0) FROM p2k_g_point_events WHERE match_id=$id")->fetchColumn();
    return $out;
}
function indexPayload(int $id,string $status):array{
    $p=['registered'=>[],'in_progress'=>[],'finished'=>[]];
    $p[$status][]=['@id'=>'https://api.chess.com/pub/match/'.$id,'time_class'=>'daily','name'=>'Fixture'];return $p;
}
function matchPayload(int $id,string $status='in_progress',int $boards=1):array{
    $board='https://api.chess.com/pub/match/'.$id.'/1';
    return ['status'=>$status,'url'=>'https://www.chess.com/club/matches/'.$id,'name'=>'Fixture','start_time'=>1790000000,'boards'=>$boards,
        'settings'=>['time_class'=>'daily','rules'=>'chess','time_control'=>'1/259200'],
        'teams'=>[
            'team1'=>['@id'=>'https://api.chess.com/pub/club/promote-to-king','name'=>'P2K','score'=>2,'players'=>[['username'=>'ximoon','board'=>$board,'played_as_white'=>'win','played_as_black'=>'win']]],
            'team2'=>['@id'=>'https://api.chess.com/pub/club/beautiful-romania','name'=>'Opponent','score'=>0,'players'=>[['username'=>'opponent','board'=>$board,'played_as_white'=>'resigned','played_as_black'=>'resigned']]],
        ]];
}
function boardPayload(int $id):array{
    $p=['username'=>'ximoon','rating'=>1700,'result'=>'win','team'=>'https://api.chess.com/pub/club/promote-to-king'];
    $o=['username'=>'opponent','rating'=>1500,'result'=>'resigned','team'=>'https://api.chess.com/pub/club/beautiful-romania'];
    return ['games'=>[
        ['url'=>'https://www.chess.com/game/daily/'.($id*10+1),'white'=>$p,'black'=>$o,'start_time'=>1790000000,'end_time'=>1791000000],
        ['url'=>'https://www.chess.com/game/daily/'.($id*10+2),'white'=>$o,'black'=>$p,'start_time'=>1790000000,'end_time'=>1791000001]
    ]];
}
$id=1986228;
$r->upsertIndex(indexPayload($id,'in_progress'));
$r->storeMatch($id,matchPayload($id));
$board=boardPayload($id);$r->storeBoard($id,1,$board);
$expected=['point_events'=>2,'games'=>2,'boards'=>1,'match_players'=>2,'points'=>2.0];
ok(hist($db,$id)===$expected,'initial two verified wins');
$before=one($db,"SELECT status,board_count,p2k_score,opponent_score,scoring_eligible,competition_points,last_verified_at,updated_at FROM p2k_g_matches WHERE match_id=$id");
foreach([404,410] as $code){
    $r->markMatchHttp($id,$code,'Chess.com internal error');
    $r->completeGfflMatch($id); // both cron and browser used to close this debt
    ok(hist($db,$id)===$expected,"HTTP $code preserves all started data");
    ok(one($db,"SELECT status,board_count,p2k_score,opponent_score,scoring_eligible,competition_points,last_verified_at,updated_at FROM p2k_g_matches WHERE match_id=$id")===$before,"HTTP $code preserves sporting facts and verification time");
    $debt=one($db,"SELECT status FROM p2k_g_gffl_match_debt WHERE match_id=$id");
    ok($debt['status']==='pending'&&$r->matchRetryPending($id),"HTTP $code leaves retry obligation");
    $retry=one($db,"SELECT retry_after,last_http_status FROM p2k_g_matches WHERE match_id=$id");
    $r->upsertIndex(indexPayload($id,'in_progress'));
    ok(one($db,"SELECT retry_after,last_http_status FROM p2k_g_matches WHERE match_id=$id")===$retry,"HTTP $code cooldown survives club index");
}
$db->exec("UPDATE p2k_g_matches SET retry_after=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE match_id=$id");
$db->exec("UPDATE p2k_g_gffl_match_debt SET due_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE match_id=$id");
ok(in_array($id,array_map('intval',array_column($r->gfflPlan(),'match_id')),true),'retry becomes claimable through GFFL');
$invalid=matchPayload($id);
$invalid['teams']['team1']['@id']='https://api.chess.com/pub/club/other-club';
ok(!empty($r->storeMatch($id,$invalid)['retry_pending']),'club identity omission rejected');
$invalid=matchPayload($id);unset($invalid['teams']['team2']);
ok(!empty($r->storeMatch($id,$invalid)['retry_pending']),'missing opponent rejected');
$invalid=matchPayload($id,'registered');
ok(!empty($r->storeMatch($id,$invalid)['retry_pending']),'started-to-registered regression rejected');
$invalid=matchPayload($id,'finished',0);
ok(!empty($r->storeMatch($id,$invalid)['retry_pending']),'board count regression rejected');
$invalid=matchPayload($id,'finished');$invalid['teams']['team1']['score']=0;
ok(!empty($r->storeMatch($id,$invalid)['retry_pending']),'false finished 0–0 rejected');
ok(hist($db,$id)===$expected,'all malformed parent responses preserve history');
$r->storeMatch($id,matchPayload($id,'finished'));
$r->completeGfflMatch($id);
ok(!$r->matchRetryPending($id)&&one($db,"SELECT status FROM p2k_g_matches WHERE match_id=$id")['status']==='finished'&&(int)one($db,"SELECT competition_points FROM p2k_g_matches WHERE match_id=$id")['competition_points']===5,'valid finished response clears retry and scores club');
ok(one($db,"SELECT status FROM p2k_g_gffl_match_debt WHERE match_id=$id")['status']==='completed','valid response completes debt');
$missing=matchPayload($id,'finished');$missing['teams']['team1']['players']=[];
$r->storeMatch($id,$missing);
ok(hist($db,$id)===$expected,'empty lineup preserves existing participation');
$partial=$board;array_pop($partial['games']);
ok(!empty($r->storeBoard($id,1,$partial)['retry_pending']),'partial completed board rejected');
ok(hist($db,$id)===$expected,'partial board does not delete game facts');
$r->markBoardHttp($id,1,404);
$b=one($db,"SELECT state,finished_game_count,needs_refresh,retry_after FROM p2k_g_boards WHERE match_id=$id");
ok($b['state']==='finished'&&(int)$b['finished_game_count']===2&&(int)$b['needs_refresh']===1&&!empty($b['retry_after']),'board 404 preserves terminal results and requeues');
$r->storeBoard($id,1,$board);
ok(hist($db,$id)===$expected,'reacquisition is idempotent');
$r->markMatchHttp($id,404,'internal error');
ok(hist($db,$id)===$expected&&$r->matchRetryPending($id),'finished match has the same protection');
$reg=1986229;$r->upsertIndex(indexPayload($reg,'registered'));
$r->storeMatch($reg,matchPayload($reg,'registered'));$r->markMatchHttp($reg,404,'not found');
ok($r->matchRetryPending($reg)&&one($db,"SELECT status FROM p2k_g_matches WHERE match_id=$reg")['status']==='registered','listed registration 404 retains registration');
$r->upsertIndex(['registered'=>[],'in_progress'=>[],'finished'=>[]]);
ok(one($db,"SELECT index_bucket FROM p2k_g_matches WHERE match_id=$reg")['index_bucket']==='absent','full club index confirms registration absent');
$r->markMatchHttp($reg,404,'not found');
$m=one($db,"SELECT status,is_void,retry_after FROM p2k_g_matches WHERE match_id=$reg");
ok($m['status']==='cancelled'&&(int)$m['is_void']===1&&$m['retry_after']===null,'unstarted registration can be cancelled');
ok(hist($db,$reg)['boards']===0,'unstarted board placeholders can be purged');
// Simulate a pre-fix terminal row rediscovered in the finished bucket.
$old=1986230;$r->upsertIndex(indexPayload($old,'registered'));
$r->storeMatch($old,matchPayload($old,'registered'));$r->upsertIndex(['registered'=>[],'in_progress'=>[],'finished'=>[]]);$r->markMatchHttp($old,404,'old behavior');
$r->upsertIndex(indexPayload($old,'finished'));
ok($r->matchRetryPending($old)&&one($db,"SELECT status FROM p2k_g_matches WHERE match_id=$old")['status']==='finished','old terminal row rediscovered finished retains retry');
$zero=matchPayload($old,'finished');$zero['teams']['team1']['score']=0;
$r->storeMatch($old,$zero);
ok(one($db,"SELECT status FROM p2k_g_matches WHERE match_id=$old")['status']==='cancelled','revived finished index alone does not misclassify legitimate 0–0');
$first=1986231;$r->upsertIndex(indexPayload($first,'registered'));
$r->storeMatch($first,matchPayload($first,'registered',2));
$r->upsertIndex(indexPayload($first,'in_progress'));
$r->storeMatch($first,matchPayload($first,'in_progress',1));
ok(one($db,"SELECT status FROM p2k_g_matches WHERE match_id=$first")['status']==='in_progress'&&hist($db,$first)['boards']===1,'first verified start can trim registration placeholders');
$before=hist($db,$id);
$r->upsertIndex(['registered'=>[],'in_progress'=>[],'finished'=>[]]);
$r->markMatchHttp($id,404,'not found');
ok(hist($db,$id)===$before,'started match remains protected after disappearance from club index');
try{$r->upsertIndex(['registered'=>[]]);throw new RuntimeException('FAIL incomplete index accepted');}catch(RuntimeException $e){ok($e->getMessage()==='Incomplete authoritative club match index','partial club index rejected before changing facts');}
echo "PASS started match lifecycle regression suite\n";
