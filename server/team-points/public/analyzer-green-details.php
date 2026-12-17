<?php
declare(strict_types=1);
require_once __DIR__.'/../src/bootstrap.php';
require_once dirname(__DIR__,2).'/team-points-green/src/AcquisitionReuse.php';
use P2K\TeamPoints\{ApiException,Auth,Http,PublicReadDatabase};
use P2K\Green\AcquisitionReuse;
try {
    Http::method('GET');Auth::requireAdmin();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $club=strtolower((string)(p2k_tp_config()['app']['club_slug']??'promote-to-king'));
    if($club!=='promote-to-king')throw new ApiException('Analyzer Green reuse is unavailable.',404,'NOT_AVAILABLE');
    $raw=$_GET['ids']??'';
    if(!is_string($raw)||strlen($raw)>850)throw new ApiException('Invalid match IDs.',400,'INVALID_IDS');
    $ids=explode(',',$raw);
    if(count($ids)>50||!preg_match('/^[1-9][0-9]{0,15}(?:,[1-9][0-9]{0,15})*$/D',$raw))throw new ApiException('Request 1–50 valid match IDs.',400,'INVALID_IDS');
    header('Cache-Control: no-store');
    $rows=AcquisitionReuse::analyzerBatch(PublicReadDatabase::core(),$club,$ids,time(),true);
    Http::json(['ok'=>true,'source'=>'green_analyzer_projection','matches'=>(object)$rows]);
}catch(ApiException $e){Http::json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->httpStatus);}
catch(Throwable $e){Http::json(['ok'=>false,'error'=>['code'=>'GREEN_UNAVAILABLE','message'=>'Green match detail projection is temporarily unavailable.']],503);}
