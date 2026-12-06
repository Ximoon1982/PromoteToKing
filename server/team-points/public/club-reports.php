<?php
declare(strict_types=1);
require_once dirname(__DIR__,3).'/api/_common.php';
require_once dirname(__DIR__,2).'/shared/FilesystemCache.php';
use P2K\TeamPoints\{Auth,PreviewIsolation,ApiException};
use P2K\TeamPoints\ClubReports\{ReportPeriod,ReportStore,ReportDataService,RecognitionPolicy};
use P2K\Shared\FilesystemCache;
try{
    $method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));$action=(string)($_GET['action']??'list');
    if($method==='GET')Auth::requireAdmin();
    elseif($method==='POST')require_admin_write('club-reports');
    else api_error(405,'METHOD_NOT_ALLOWED','GET or POST required.');
    header('Cache-Control: private, no-store');
    if(PreviewIsolation::active()){
        if($method==='GET'&&$action==='list')json_response(200,['ok'=>true,'preview'=>true,'reports'=>[]]);
        if($method==='GET'&&in_array($action,['preview-template','preview-section'],true)){
            $p=ReportPeriod::make((string)($_GET['type']??''),(int)($_GET['year']??0),(int)($_GET['number']??0));
            $eligibility=(string)($_GET['eligibility']??'current');
            $template=ReportStore::template($p,$eligibility);
            if($action==='preview-template')json_response(200,['ok'=>true,'report'=>$template]);
            $key=(string)($_GET['section']??'');
            if(!isset($template['sections'][$key])||$template['sections'][$key]['mode']==='manual')throw new InvalidArgumentException('Invalid preview section.');
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            $start=microtime(true);
            try{$data=(new ReportDataService())->section($key,$p,$eligibility);json_response(200,['ok'=>true,'data'=>$data,'duration_seconds'=>round(microtime(true)-$start,3)]);}
            catch(Throwable $e){error_log('CRG preview '.$key.': '.$e->getMessage());api_error(503,'PREVIEW_SOURCE_UNAVAILABLE','Preview source unavailable; no production state changed.');}
        }
        api_error(403,'PREVIEW_READ_ONLY','Candidate preview does not access production report drafts.');
    }
    $config=p2k_tp_config();$root=FilesystemCache::runtimeRoot($config['storage']??[]).'/club-reports';
    $store=new ReportStore($root);$club=(string)$config['app']['club_slug'];
    if($method==='GET'){
        if($action==='list')json_response(200,['ok'=>true,'preview'=>false,'reports'=>$store->listing()]);
        if($action==='get')json_response(200,['ok'=>true,'report'=>RecognitionPolicy::publicationView($store->get((string)($_GET['id']??'')),$club)]);
        api_error(400,'INVALID_ACTION','Unknown report action.');
    }
    $body=body_json(1048576);
    if($action==='create'){
        $p=ReportPeriod::make((string)($body['type']??''),(int)($body['year']??0),(int)($body['number']??0));
        json_response(200,['ok'=>true,'report'=>$store->create($p,(string)($body['eligibility']??'current'))]);
    }
    if(!in_array($action,['save','generate'],true))api_error(400,'INVALID_ACTION','Unknown report action.');
    $id=(string)($body['id']??'');$revision=(int)($body['revision']??0);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $report=$store->change($id,$revision,static function(array $r)use($action,$body):array{
        if($action==='save')return ReportStore::edit($r,$body);
        $key=(string)($body['section']??'');
        if(!isset($r['sections'][$key])||$r['sections'][$key]['mode']==='manual')throw new InvalidArgumentException('Unknown automatic section.');
        $s=&$r['sections'][$key];$started=microtime(true);
        try{
            $data=(new ReportDataService())->section($key,$r['period'],$r['eligibility']);
            $s['data']=$data;$s['state']='ready';$s['error']=null;$s['generated_at']=gmdate(DATE_ATOM);
            if($key==='recruitment')$s['selected']=array_values(array_intersect($s['selected'],array_column($data['candidates']??[],'id')));
        }catch(Throwable $e){error_log('CRG '.$key.': '.$e->getMessage());$s['state']='failed';$s['error']='Source unavailable or query failed. Previous data, if any, retained; retry this section.';}
        $s['duration_seconds']=round(microtime(true)-$started,3);unset($s);return $r;
    });
    json_response(200,['ok'=>true,'report'=>RecognitionPolicy::publicationView($report,$club)]);
}catch(ApiException $e){api_error($e->httpStatus,$e->errorCode,$e->getMessage(),$e->details);}
catch(InvalidArgumentException $e){api_error(400,'INVALID_REPORT_REQUEST',$e->getMessage());}
catch(Throwable $e){error_log('CRG: '.$e->getMessage());api_error(503,'REPORT_UNAVAILABLE','Report storage or service unavailable.');}
