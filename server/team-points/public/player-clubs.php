<?php
declare(strict_types=1);
require_once __DIR__.'/../src/bootstrap.php';
require_once dirname(__DIR__,2).'/team-points-green/src/PlayerClubMemberships.php';
use P2K\TeamPoints\{ApiException,Http,PublicReadDatabase};
use P2K\Green\PlayerClubMemberships;
try{
    Http::method('GET');$username=trim((string)($_GET['username']??''));
    if(!preg_match('/^[A-Za-z0-9_-]{2,25}$/D',$username))throw new ApiException('A valid Chess.com username is required.',400,'INVALID_USERNAME');
    $club=strtolower((string)(p2k_tp_config()['app']['club_slug']??'promote-to-king'));
    $snapshot=PlayerClubMemberships::forUsername(PublicReadDatabase::core(),$username,time(),$club);
    header('Cache-Control: no-store');
    Http::json(['ok'=>true,'fresh'=>$snapshot['fresh'],'checked_at'=>$snapshot['checked_at'],'clubs'=>array_map(static fn($slug)=>['@id'=>'https://api.chess.com/pub/club/'.$slug,'url'=>'https://www.chess.com/club/'.$slug],$snapshot['clubs'])]);
}catch(ApiException $e){Http::json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->httpStatus);}
catch(Throwable $e){Http::json(['ok'=>false,'error'=>['code'=>'MEMBERSHIP_UNAVAILABLE','message'=>'Stored memberships are temporarily unavailable.']],503);}
