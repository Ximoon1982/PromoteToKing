<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/bootstrap.php';
use P2K\TeamPoints\ApiException;
use P2K\TeamPoints\PublicReadDatabase;
use P2K\TeamPoints\Http;
use P2K\TeamPoints\Repository;
use P2K\TeamPoints\Auth;
require_once dirname(__DIR__,2).'/team-points-green/src/PlayerClubMemberships.php';
use P2K\Green\PlayerClubMemberships;
require_once dirname(__DIR__,2).'/team-points-green/src/AcquisitionReuse.php';
use P2K\Green\AcquisitionReuse;
try {
    // Lightweight Core rating query only. PublicReadDatabase::core() still validates
    // the Green Core/Analytics pair; this path does not run population-wide Analytics.
    Http::method('GET');
    $config=p2k_tp_config();
    $club=strtolower((string)($config['app']['club_slug']??'promote-to-king'));
    $rules=strtolower(trim((string)($_GET['rules']??'chess')));
    if(!in_array($rules,['chess','standard','chess960','960'],true)) throw new ApiException('rules must be chess or chess960.',400,'INVALID_RULES');
    $core=PublicReadDatabase::core();$repo=new Repository($core);
    if (!$repo->schemaInstalled()) throw new ApiException('Team Points schema must be upgraded by CRON/installation before public reads.',503,'SCHEMA_NOT_INSTALLED');
    $pool=$repo->recruitmentRatingPool($club,$rules);
    if(isset($_GET['opponent'])){
        $slug=PlayerClubMemberships::slug($_GET['opponent']);
        if($slug===null)throw new ApiException('A valid opponent club is required.',400,'INVALID_OPPONENT');
        // The legacy rating pool stays public. Bulk membership comparisons are
        // restricted to a secured administrator session; unauthorized clients
        // get unknown states, so the existing live verification remains safe.
        $membership=[];$authorized=false;
        try{Auth::requireAdmin();$authorized=true;}catch(ApiException){}
        $facts=[];
        if($authorized){
            $membership=PlayerClubMemberships::forOpponent($core,$slug,time(),$club);
            if($club==='promote-to-king'){
                try{$facts=AcquisitionReuse::recruitment($core,$rules,time());$pool['green_reuse']=true;}catch(\Throwable){$pool['green_reuse']=false;}
            }
        }
        header('Cache-Control: no-store');
        foreach($pool['rows'] as &$row){
            $row['opponent_membership']=$membership[$row['username_key']]??null;
            if(!empty($pool['green_reuse']))$row['green_facts']=$facts[$row['username_key']]??[];
        }
        unset($row);
    }
    Http::json(['ok'=>true,'club_slug'=>$club,'server_utc'=>gmdate(DATE_ATOM)] + $pool);
} catch(ApiException $e){
    Http::json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->httpStatus);
} catch(Throwable $e){
    error_log('P2K recruitment rating pool: '.$e);
    Http::json(['ok'=>false,'error'=>['code'=>'SERVER_ERROR','message'=>'The stored recruitment rating pool is temporarily unavailable.']],500);
}
