<?php
declare(strict_types=1);
require_once __DIR__.'/../src/bootstrap.php';
use P2K\TeamPoints\LppmService;
use P2K\TeamPoints\Http;
try {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')Http::json(['ok'=>false,'error'=>['message'=>'GET required']],405);
    $window=(string)($_GET['window']??'90d');
    if(!isset(LppmService::WINDOWS[$window]))Http::json(['ok'=>false,'error'=>['message'=>'Invalid trend window']],400);
    $service=new LppmService(p2k_tp_config());
    if(($_GET['view']??'')==='health')Http::json(['ok'=>true,'health'=>$service->health()]);
    $result=$service->model($window);
    // All values are public club aggregates; no admin credentials or database data.
    Http::json($result);
}catch(Throwable $e){error_log('LPPM read: '.$e->getMessage());Http::json(['ok'=>false,'error'=>['message'=>'LPPM observations unavailable']],503);}
