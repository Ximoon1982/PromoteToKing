<?php
declare(strict_types=1);
require_once __DIR__.'/../src/bootstrap.php';
use P2K\TeamPoints\{ApiException,Auth,Http,PublicReadDatabase};
try {
    Http::method('GET'); Auth::requireAdmin();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    header('Cache-Control: no-store');
    $club=strtolower((string)(p2k_tp_config()['app']['club_slug']??'promote-to-king'));
    if($club!=='promote-to-king')throw new ApiException('Green rating reuse is unavailable.',404,'NOT_AVAILABLE');
    $raw=$_GET['names']??''; $variant=$_GET['variant']??'';
    if(!is_string($raw)||strlen($raw)>3240||!preg_match('/^[a-z0-9_-]{1,80}(?:,[a-z0-9_-]{1,80})*$/D',$raw)||!in_array($variant,['chess','chess960'],true))throw new ApiException('Invalid rating query.',400,'INVALID_QUERY');
    $names=array_values(array_unique(explode(',',$raw)));
    if(count($names)>40)throw new ApiException('Request at most 40 players.',400,'INVALID_QUERY');
    $field=$variant==='chess960'?'chess960_rating':'daily_rating';
    $marks=implode(',',array_fill(0,count($names),'?'));
    $db=PublicReadDatabase::core();
    // Fail closed on missing negative-evidence table: the browser can acquire stats normally.
    $q=$db->prepare("SELECT p.username_key,p.$field AS rating,p.stats_checked_at,p.account_status,f.observed_at,f.value_num FROM p2k_g_players p LEFT JOIN p2k_g_recruitment_facts f ON f.chess_player_id=p.chess_player_id AND f.username_key=p.username_key AND f.kind='stats' WHERE p.current_member=1 AND p.chess_player_id IS NOT NULL AND p.username_key IN ($marks)");
    $q->execute($names); $out=[]; $now=time();
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $stamp=is_string($r['stats_checked_at'])?strtotime($r['stats_checked_at'].' UTC'):false;
        $rating=$r['rating'];
        if(!$stamp||$stamp<$now-3600||$stamp>$now+120||!is_numeric($rating)||(int)$rating<=0||str_starts_with(strtolower((string)$r['account_status']),'closed'))continue;
        if(is_numeric($r['value_num'])&&(float)$r['value_num']<0&&(int)$r['observed_at']>=$stamp)continue;
        $out[$r['username_key']]=['rating'=>(int)$rating,'rating_at'=>$stamp];
    }
    Http::json(['ok'=>true,'ratings'=>(object)$out]);
}catch(ApiException $e){Http::json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->httpStatus);}
catch(Throwable $e){Http::json(['ok'=>false,'error'=>['code'=>'GREEN_UNAVAILABLE','message'=>'Green rating reuse unavailable.']],503);}
