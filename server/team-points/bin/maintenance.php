<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Team Points maintenance requires PHP CLI.\n");
    exit(2);
}

// Emit a trace before bootstrap/database access so early failures are visible.
$maintStarted=microtime(true);
$maintTrace=getenv('P2K_MAINT_TRACE')==='1';
$maintStage=static function(string $stage) use($maintTrace,$maintStarted):void {
    if ($maintTrace) fwrite(STDERR,sprintf("[maintenance +%.3fs] %s\n",microtime(true)-$maintStarted,$stage));
};
$maintStage('php-enter');
if($maintTrace)register_shutdown_function(static function() use($maintStage):void {
    $e=error_get_last();
    if(is_array($e)&&in_array((int)($e['type']??0),[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)){
        // No exception message, path, environment, credentials, or request token in the persistent log.
        $maintStage('fatal-type-'.(int)$e['type']);
    }
});
$maintStage('bootstrap-start');
require_once dirname(__DIR__).'/src/bootstrap.php';
$maintStage('bootstrap-ready');

use P2K\TeamPoints\ChessApi;
use P2K\TeamPoints\CronMaintenanceCoordinator;
use P2K\TeamPoints\PublicReadDatabase;
use P2K\TeamPoints\FairPlayPriorityRunner;
use P2K\TeamPoints\Repository;

$seconds=max(25,min(50,(int)($argv[1]??45)));
$started=microtime(true);
$hardDeadline=$started+$seconds;
$maintStage('core-connect-start');
$core=PublicReadDatabase::core();
$maintStage('core-connected');
$maintStage('analytics-connect-start');
$analytics=PublicReadDatabase::analytics();
$maintStage('database-connected');
$repository=new Repository($core,$analytics);
$traceStage=$maintStage;
$statementBudget=max(1.0,$hardDeadline-microtime(true)-2.0);
foreach([$core,$analytics] as $pdo){
    try{$pdo->exec('SET SESSION max_statement_time='.number_format(min(20.0,$statementBudget),3,'.',''));}catch(Throwable){}
}
$traceStage('schema-check-start');
if(!$repository->schemaInstalled())throw new RuntimeException('Team Points baseline schema is not ready.');
$traceStage('baseline-schema-ready');

$config=p2k_tp_config();
$club=strtolower((string)($config['app']['club_slug']??'promote-to-king'));
$lock='p2k_tp_maintenance_'.substr(preg_replace('/[^a-z0-9_-]+/i','-',$club)?:'club',0,48);
$traceStage('lock-acquire-start');
$q=$core->prepare('SELECT GET_LOCK(?,0)');
$q->execute([$lock]);
if((int)$q->fetchColumn()!==1){
    $traceStage('lock-busy');
    fwrite(STDOUT,json_encode(['ok'=>true,'busy'=>true,'version'=>'2.15.0'],JSON_UNESCAPED_SLASHES).PHP_EOL);
    exit(0);
}

$traceStage('lock-acquired');
$out=[
    'ok'=>true,
    'version'=>'2.15.1',
    'club_slug'=>$club,
    'database_route'=>'green-production',
    'core_database'=>(string)$core->query('SELECT DATABASE()')->fetchColumn(),
    'analytics_database'=>(string)$analytics->query('SELECT DATABASE()')->fetchColumn(),
    'fair_play_priority'=>null,
    'lane_order'=>[],
    'lanes'=>[],
];

try{
    // Preserve the current cron-club Fair Play fast path before the general
    // maintenance lanes. It checks newly-finished and active matches only;
    // historical backfill remains retired once complete.
    try{
        $traceStage('fair-play-priority-start');
        $priorityDeadline=min($hardDeadline-4.0,microtime(true)+5.0);
        $out['fair_play_priority']=(new FairPlayPriorityRunner(
            $core,
            $repository,
            new ChessApi($repository),
            $club
        ))->run($priorityDeadline,0);
        $traceStage('fair-play-priority-end');
    }catch(Throwable $e){
        $out['fair_play_priority']=['ran'=>false,'error'=>$e->getMessage()];
    }

    // One bounded anonymous sample every six hours, inside the existing lock.
    // No new worker, no OAuth/player acquisition, no canonical database writes.
    try {
        $out['lppm']=(new \P2K\TeamPoints\LppmService($config))->collect(min($hardDeadline-18.0,microtime(true)+6.0));
        $traceStage('lppm-'.$out['lppm']['status']);
    }catch(Throwable $e){$out['lppm']=['status'=>'failed'];$traceStage('lppm-failed');}
    // Alternate which lane runs first each five-minute invocation. This prevents
    // Club or Player maintenance from being systematically starved if an earlier
    // class consumes most of the bounded shared-host runtime budget.
    $minute=(int)gmdate('i');
    $order=($minute%2===0)?['club','player']:['player','club'];
    $out['lane_order']=$order;

    // Reserve a bounded SMTP window only when automatic verification is enabled,
    // a queued/expired request exists, and both normal lanes still have a budget.
    // Fair-play and LPPM priorities above remain unchanged.
    $verificationReserved=false;$recruitmentReserved=false;$laneHardDeadline=$hardDeadline;$deliveryLane=null;
    $out['verification_transport']=['status'=>'paused_or_idle'];$out['recruitment_transport']=['status'=>'paused_or_idle'];
    if($club==='promote-to-king'&&$hardDeadline-microtime(true)>=30.0){
        try{
            require_once dirname(__DIR__,2).'/emailalerts/src/VerificationWorker.php';
            require_once dirname(__DIR__,2).'/emailalerts/src/DeliveryLane.php';
            $deliveryRoot=\P2K\EmailAlerts\VerificationWorker::publicRoot();
            if($deliveryRoot)$deliveryLane=\P2K\EmailAlerts\DeliveryLane::acquire($deliveryRoot,false,time());
            if($deliveryLane&&\P2K\EmailAlerts\Registry::open($deliveryRoot)->automaticDeliveryDue(time())){
                if(\P2K\EmailAlerts\VerificationWorker::pending($club)){
                    $verificationReserved=true;$laneHardDeadline=$hardDeadline-\P2K\EmailAlerts\VerificationWorker::BUDGET;
                }else{
                    require_once dirname(__DIR__,2).'/emailalerts/src/SenderWorker.php';
                    if(\P2K\EmailAlerts\SenderWorker::pending($club)){
                        $recruitmentReserved=true;$laneHardDeadline=$hardDeadline-\P2K\EmailAlerts\SenderWorker::BUDGET;
                    }
                }
            }elseif($deliveryRoot){
                $out['verification_transport']=$out['recruitment_transport']=['status'=>$deliveryLane?'rate_limited':'dedicated_or_busy'];
            }
        }catch(Throwable){$out['verification_transport']=['status'=>'deferred'];}
    }
    if(!$verificationReserved&&!$recruitmentReserved&&$deliveryLane){$deliveryLane->release();$deliveryLane=null;}
    foreach($order as $index=>$lane){
        $lanesLeft=count($order)-$index;
        $remaining=max(0.0,$laneHardDeadline-microtime(true)-2.0);
        if($remaining<6.0){
            $out['lanes'][$lane]=['ran'=>false,'deferred'=>true,'reason'=>'maintenance_budget_exhausted'];
            continue;
        }
        $slice=max(6.0,$remaining/$lanesLeft);
        $laneDeadline=min($laneHardDeadline-1.5,microtime(true)+$slice);
        $traceStage('lane-'.$lane.'-start');
        $out['lanes'][$lane]=(new CronMaintenanceCoordinator(
            $core,
            $analytics,
            $repository,
            $config,
            $lane,
            $laneDeadline
        ))->run();
        $traceStage('lane-'.$lane.'-end');
    }

    if($verificationReserved){
        try{
            try{$core->exec('SET SESSION max_statement_time=1.0');}catch(Throwable){}
            $out['verification_transport']=\P2K\EmailAlerts\VerificationWorker::maintenance($core,$club,min($hardDeadline-2.0,microtime(true)+\P2K\EmailAlerts\VerificationWorker::BUDGET-2.0));
            $traceStage('pra-verification-'.($out['verification_transport']['status']??'unknown'));
        }catch(Throwable){$out['verification_transport']=['status'=>'deferred'];}
        finally{try{$core->exec('SET SESSION max_statement_time=0');}catch(Throwable){}}
    }
    if($recruitmentReserved){
        try{
            try{$core->exec('SET SESSION max_statement_time=1.0');}catch(Throwable){}
            $out['recruitment_transport']=\P2K\EmailAlerts\SenderWorker::maintenance($core,$club,min($hardDeadline-2.0,microtime(true)+\P2K\EmailAlerts\SenderWorker::BUDGET-2.0));
            $traceStage('pra-sender-'.($out['recruitment_transport']['status']??'unknown'));
        }catch(Throwable){$out['recruitment_transport']=['status'=>'deferred'];}
        finally{try{$core->exec('SET SESSION max_statement_time=0');}catch(Throwable){}}
    }
    if($deliveryLane){$deliveryLane->release();$deliveryLane=null;}
    // PRA-C: planning-only bounded slice in the existing active-release
    // worker. Preserve all earlier maintenance priorities; no extra CRON.
    if($club==='promote-to-king'&&microtime(true)+2.0<$hardDeadline){
        try{
            require_once dirname(__DIR__,2).'/emailalerts/src/Planner.php';
            try{$core->exec('SET SESSION max_statement_time=1.0');}catch(Throwable){}
            $out['recruitment_planning']=\P2K\EmailAlerts\Planner::maintenance($core,$club,min($hardDeadline-1.0,microtime(true)+5.0));
            $traceStage('pra-planning-'.($out['recruitment_planning']['status']??'unknown'));
        }catch(Throwable){$out['recruitment_planning']=['status'=>'deferred'];$traceStage('pra-planning-deferred');}
        finally{try{$core->exec('SET SESSION max_statement_time=0');}catch(Throwable){}}
    }else{$out['recruitment_planning']=['status'=>'deferred'];}
    $traceStage('maintenance-complete');
    $out['elapsed_ms']=(int)round((microtime(true)-$started)*1000);
    $out['remaining_seconds']=max(0.0,round($hardDeadline-microtime(true),3));
    fwrite(STDOUT,json_encode($out,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL);
}finally{
    try{$r=$core->prepare('SELECT RELEASE_LOCK(?)');$r->execute([$lock]);}catch(Throwable){}
    $traceStage('lock-released');
}
