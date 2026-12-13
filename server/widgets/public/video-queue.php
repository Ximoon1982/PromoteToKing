<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/api/_common.php';
require_once __DIR__.'/../src/VideoQueueAdmin.php';
use P2K\Widgets\VideoQueueAdmin;
use P2K\TeamPoints\Auth;
use P2K\TeamPoints\PreviewIsolation;
try{
    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
    $action=(string)($_GET['action']??'status');
    if($method==='GET')Auth::requireAdmin();
    else if($method==='POST')require_admin_write('widgets');
    else api_error(405,'METHOD_NOT_ALLOWED','Unsupported queue request.');
    if(PreviewIsolation::active()){
        if($method==='GET'&&$action==='status')json_response(200,['ok'=>true,'preview'=>true,'installed'=>false,'jobs'=>[],'latest'=>[],'published'=>[],'active'=>0,'total'=>0]);
        api_error(403,'PREVIEW_READ_ONLY','Candidate preview cannot access or modify the production queue.');
    }
    // Shared private IONOS directory outside the release trees, installed in Increment 3.
    $root=(string)(getenv('P2K_VWE_QUEUE_DIR')?:'/kunden/homepages/43/d141198007/htdocs/.p2k/vwe-github');
    $q=new VideoQueueAdmin($root,dirname(__DIR__,3).'/tools/vwe-release.json');
    if($method==='GET'&&in_array($action,['status','health'],true)){
        $published=[];
        foreach(VideoQueueAdmin::WIDGETS as $w){
            $p=root_dir().'/data/widgets/video-poc'.($w==='club-progress'?'':'/'.$w).'/'.$w.'.mp4';
            if(is_file($p))$published[$w]=['bytes'=>filesize($p),'published_at'=>gmdate('c',(int)filemtime($p))];
        }
        $health=VideoQueueAdmin::publicationHealth($q->scheduleStatus(),$published,time());
        if($action==='health')json_response(200,['ok'=>true,'health'=>$health]);
        json_response(200,['ok'=>true,'published'=>$published,'health'=>$health]+$q->status());
    }
    if($method==='GET'&&$action==='preview'){
        $b=$q->preview((string)($_GET['id']??''),(string)($_GET['widget']??''));
        header('Content-Type: video/mp4');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
        header('Content-Length: '.strlen($b));echo $b;exit;
    }
    if($method==='POST'&&$action==='publication-policy'){
        $d=body_json(4096);
        if(!is_string($d['widget']??null)||!is_bool($d['enabled']??null))throw new InvalidArgumentException('Select a widget and publication mode.');
        json_response(200,['ok'=>true]+$q->setPublication($d['widget'],$d['enabled']));
    }
    if($method==='POST'&&$action==='recovery-check'){
        $d=body_json(4096);
        if(!is_string($d['widget']??null)||!is_string($d['request_id']??null))throw new InvalidArgumentException('Select a blocked request.');
        json_response(200,['ok'=>true]+$q->requestRecovery($d['widget'],$d['request_id']));
    }
    if($method==='POST'&&$action==='schedule-policy'){
        $d=body_json(4096);
        if(!is_string($d['widget']??null)||!is_array($d['policy']??null))throw new InvalidArgumentException('Select a widget and scheduling policy.');
        json_response(200,['ok'=>true]+$q->setSchedule($d['widget'],$d['policy']));
    }
    if($method==='POST'&&in_array($action,['enqueue','retry'],true)){
        $d=body_json(4096);
        if($action==='enqueue'&&!is_array($d['widgets']??null))throw new InvalidArgumentException('Select widgets.');
        if($action==='retry'&&!is_string($d['request_id']??null))throw new InvalidArgumentException('Select a failed request.');
        json_response(200,['ok'=>true]+$q->enqueue($action==='enqueue'?$d['widgets']:[], $action==='retry'?$d['request_id']:null));
    }
    api_error(405,'METHOD_NOT_ALLOWED','Unsupported queue action.');
}catch(\P2K\TeamPoints\ApiException $e){api_error($e->httpStatus,$e->errorCode,$e->getMessage(),$e->details);}
catch(InvalidArgumentException $e){api_error(400,'INVALID_QUEUE_REQUEST',$e->getMessage());}
catch(Throwable $e){error_log('VWE admin: '.$e->getMessage());api_error(503,'QUEUE_UNAVAILABLE','Queue unavailable or busy. Check private queue configuration and retry.');}
