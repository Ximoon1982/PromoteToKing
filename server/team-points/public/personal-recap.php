<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/api/_common.php';
require_once dirname(__DIR__,2).'/shared/FilesystemCache.php';
use P2K\TeamPoints\{Auth,OAuthSession,PreviewIsolation,ApiException};
use P2K\TeamPoints\PersonalRecap\{Metrics,Store,Comparison,Reference};
use P2K\Shared\FilesystemCache;
try{
    header('Cache-Control: private, no-store');header('X-Robots-Tag: noindex, nofollow');
    $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');$action=(string)($_GET['action']??'view');
    if((string)($_GET['y']??'2026')!=='2026')api_error(404,'EDITION_NOT_FOUND','Edition not available.');
    if($action==='view'){
        if($method!=='GET')api_error(405,'METHOD','GET required.');
        $requested=trim((string)($_GET['member']??''));
        if(PreviewIsolation::active()){Auth::requireAdmin();$name=Metrics::key($requested!==''?$requested:OAuthSession::authenticatedUsername());if(session_status()===PHP_SESSION_ACTIVE)session_write_close();json_response(200,['ok'=>true,'preview'=>true,'recap'=>Comparison::apply(Metrics::open()->compute($name),Reference::cached())]);}
        $viewer=OAuthSession::authenticatedUsername();if($viewer==='')api_error(401,'LOGIN_REQUIRED','Sign in with Chess.com to see your recap.');
        $name=Metrics::key($requested!==''?$requested:$viewer);
        if(!hash_equals($name,$viewer))api_error(403,'MEMBER_MISMATCH','This recap is available only to its member.');
        $m=Metrics::open();if(!$m->member($viewer))api_error(403,'MEMBER_REQUIRED','Current P2K membership required.');
        $store=new Store(FilesystemCache::runtimeRoot(p2k_tp_config()['storage']??[]).'/personal-recap/2026');
        $status=$store->status();if(!$status['published']||!isset($status['done'][$name]))api_error(404,'NOT_PUBLISHED','Your recap is not published yet.');
        $recap=$store->get($name);if(!$recap)api_error(404,'RECAP_UNAVAILABLE','Recap unavailable.');
        try{$store->record($viewer);}catch(Throwable $e){error_log('PYR access: '.$e->getMessage());}
        json_response(200,['ok'=>true,'recap'=>$store->decorate($recap,false,$m)]);
    }
    if($method==='GET')Auth::requireAdmin();elseif($method==='POST')require_admin_write('personal-recap');else api_error(405,'METHOD','GET or POST required.');
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(PreviewIsolation::active()&&$method==='GET'&&$action==='preview'){$name=Metrics::key((string)($_GET['member']??'ximoon'));json_response(200,['ok'=>true,'preview'=>true,'recap'=>Comparison::apply(Metrics::open()->compute($name),Reference::cached())]);}
    if(PreviewIsolation::active())json_response(200,['ok'=>true,'preview'=>true,'status'=>['total'=>0,'completed'=>0,'failed'=>0,'remaining'=>0,'published'=>false],'views'=>[],'generation_open'=>false]);
    $store=new Store(FilesystemCache::runtimeRoot(p2k_tp_config()['storage']??[]).'/personal-recap/2026');
    if($method==='GET'){
        if($action==='status')json_response(200,['ok'=>true,'status'=>$store->status(),'views'=>$store->views(),'generation_open'=>gmdate('Y-m-d')>=Metrics::EXCLUSIVE]);
        if($action==='preview'){$name=Metrics::key((string)($_GET['member']??'ximoon'));$m=Metrics::open();$saved=isset($store->status()['done'][$name])?$store->get($name):null;json_response(200,['ok'=>true,'preview'=>true,'recap'=>$saved?$store->decorate($saved,true,$m):$store->decorate($m->compute($name),true)]);}
        api_error(400,'ACTION','Unknown action.');
    }
    $body=body_json(8192);
    if($action==='bootstrap-sample'){
        $m=Metrics::open();Reference::cached();$state=$store->start($m->members(),true);
        if(!$state['published']&&in_array('ximoon',$state['members'],true))$state=$store->step($m,'ximoon',true);
        json_response(200,['ok'=>true,'status'=>$state]);
    }
    if($action==='start')Reference::cached();
    $status=match($action){'start'=>$store->start(Metrics::open()->members()),'step'=>$store->step(Metrics::open(),isset($body['member'])?(string)$body['member']:null),'retry'=>$store->retry(),'exclude-departed'=>$store->excludeDeparted(Metrics::open()),'repair-comparison'=>$store->repairComparison(),'publish'=>$store->publication(true),'unpublish'=>$store->publication(false),default=>throw new InvalidArgumentException('Unknown action.')};
    json_response(200,['ok'=>true,'status'=>$status]);
}catch(ApiException $e){api_error($e->httpStatus,$e->errorCode,$e->getMessage());}catch(InvalidArgumentException $e){api_error(400,'RECAP_REQUEST',$e->getMessage());}catch(Throwable $e){error_log('PYR: '.$e->getMessage());api_error(503,'RECAP_UNAVAILABLE','Recap source or storage unavailable; retry in administration.');}
