<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');
require_once dirname(__DIR__).'/src/DeliveryLane.php';
use P2K\EmailAlerts\{Registry,VerificationWorker,DeliveryLane};
use P2K\Green\GreenConfig;
$deadline=microtime(true)+20.0;
try{
    $root=VerificationWorker::publicRoot();
    if(!$root||!is_dir(Registry::privateRoot($root))){echo "{\"status\":\"inactive_runtime\"}\n";exit;}
    $result=DeliveryLane::tick($root,static function(){
        require_once dirname(__DIR__,2).'/team-points/src/bootstrap.php';
        require_once dirname(__DIR__,2).'/team-points-green/src/GreenConfig.php';
        if(GreenConfig::clubSlug()!==Registry::CLUB)throw new RuntimeException('Invalid club.');
        $core=GreenConfig::core();
        if((int)$core->query('SELECT COALESCE(MAX(version),0) FROM p2k_core_schema_version')->fetchColumn()<17)throw new RuntimeException('Green schema unavailable.');
        $core->exec('SET SESSION max_statement_time=1.0');
        return $core;
    },$deadline);
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    exit($result['status']==='worker_error'?1:0);
}catch(Throwable){echo "{\"status\":\"worker_error\"}\n";exit(1);}
