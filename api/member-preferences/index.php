<?php
declare(strict_types=1);

use P2K\MemberPreferences\Preferences;
use P2K\MemberPreferences\RevisionConflict;
use P2K\TeamPoints\OAuthSession;
use P2K\TeamPoints\Auth;
use P2K\TeamPoints\PreviewIsolation;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
function respond(int $status,array $body): never {
    http_response_code($status);
    echo json_encode($body,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);exit;
}
function fail(int $status,string $message): never {
    respond($status,['ok'=>false,'error'=>['message'=>$message]]);
}
$method=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');fail(405,'Method not allowed.');}
try {
    require_once dirname(__DIR__,2).'/server/team-points/src/bootstrap.php';
    require_once dirname(__DIR__,2).'/server/member-preferences/src/Preferences.php';
    if(PreviewIsolation::active()){
        if(!PreviewIsolation::adminReadAuthorized())fail(401,'Sign in with Chess.com.');
        if($method!=='GET')fail(403,'Preference saving is disabled in candidate preview.');
        respond(200,['ok'=>true,'username'=>PreviewIsolation::username(),'preview'=>true,'revision'=>0,'preferences'=>Preferences::DEFAULTS]);
    }
    $session=OAuthSession::sessionInfo();
    $profile=$session['profile']??[];
    $username=strtolower(trim((string)($profile['username']??'')));
    if(($session['authenticated']??false)!==true||!preg_match('/^[a-z0-9_-]{1,80}$/D',$username))fail(401,'Sign in with Chess.com.');
    $key=Preferences::accountKey($profile);
    if($method==='POST'){
        try{Auth::enforceSameOrigin();OAuthSession::assertCsrf((string)($_SERVER['HTTP_X_P2K_OAUTH_CSRF']??''));}
        catch(\Throwable){fail(403,'Request validation failed.');}
    }
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $root=(string)(getenv('P2K_PUBLIC_ROOT')?:dirname(__DIR__,2));
    $store=new Preferences(rtrim($root,'/').'/data/user-settings/member-preferences');
    if($method==='GET')respond(200,['ok'=>true,'username'=>$username]+$store->read($key));
    if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]))!=='application/json')fail(415,'JSON required.');
    $raw=file_get_contents('php://input',false,null,0,4097);
    if($raw===false||strlen($raw)>4096)fail(413,'Request is too large.');
    try{$body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){fail(400,'Invalid JSON.');}
    if(!is_array($body)||count($body)!==2||!is_int($body['revision']??null)||$body['revision']<0)fail(400,'Invalid preference revision.');
    $preferences=Preferences::validate($body['preferences']??null);
    respond(200,['ok'=>true,'username'=>$username]+$store->save($key,$preferences,$body['revision']));
} catch(RevisionConflict){fail(409,'Preferences changed in another session. Reload them before saving.');}
catch(InvalidArgumentException $e){fail(400,$e->getMessage());}
catch(\Throwable){fail(503,'Personal preferences are temporarily unavailable.');}
